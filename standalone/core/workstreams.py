"""Private owner-specific workstream portfolio; no writes to underlying CRM records."""
import json
import re
from datetime import date
from decimal import Decimal, InvalidOperation

from django import forms
from django.contrib import messages
from django.contrib.auth.decorators import login_required
from django.core.exceptions import ValidationError
from django.db import transaction
from django.db.models import Q
from django.shortcuts import get_object_or_404, redirect, render
from django.views.decorators.http import require_http_methods
from django.views.decorators.cache import never_cache
from .models import Workstream, Tender, Lead
from .portal import membership

EDIT = ('business', 'title', 'priority', 'status', 'proposed_owner', 'execution_route',
        'next_due', 'date_basis', 'evidence_level', 'latest_position', 'next_action', 'blocker', 'source_reference')
CLOSED = ('Complete', 'Closed')
MAX_BYTES = 512_000


class WorkstreamForm(forms.ModelForm):
    class Meta:
        model = Workstream
        fields = EDIT
        widgets = {'next_due': forms.DateInput(attrs={'type': 'date'}, format='%Y-%m-%d')}


class ImportForm(forms.Form):
    dataset = forms.FileField(help_text='Choose the private master-register JSON. Preview first, then select the same file to import.')
    apply = forms.BooleanField(required=False, label='Import new workstreams (do not overwrite existing records)')


def private_records(request, slug):
    member = membership(request, slug, admin=True)
    return member, Workstream.objects.filter(organization=member.organization, portfolio_owner=request.user)


@login_required
@never_cache
@require_http_methods(['GET'])
def portfolio(request, slug):
    member, records = private_records(request, slug)
    filtered = records
    for field in ('business', 'status', 'priority'):
        value = request.GET.get(field, '')
        if value:
            filtered = filtered.filter(**{field: value})
    q = request.GET.get('q', '').strip()[:200]
    if q:
        filtered = filtered.filter(Q(external_id__icontains=q) | Q(title__icontains=q) | Q(proposed_owner__icontains=q) | Q(execution_route__icontains=q))
    context = {'slug': slug, 'records': filtered.order_by('next_due', 'external_id'),
               'total': records.count(), 'active': records.exclude(status__in=CLOSED).count(),
               'urgent': records.exclude(status__in=CLOSED).filter(priority='Urgent').count(),
               'choices': [('business', Workstream.BUSINESS), ('status', Workstream.STATUS), ('priority', Workstream.PRIORITY)],
               'filters': request.GET, 'q': q}
    return render(request, 'core/workstreams.html', context)


@login_required
@never_cache
@require_http_methods(['GET', 'POST'])
def detail(request, slug, pk):
    member, records = private_records(request, slug)
    item = get_object_or_404(records, pk=pk)
    form = WorkstreamForm(request.POST or None, instance=item)
    if request.method == 'POST' and form.is_valid():
        form.save()
        messages.success(request, 'Workstream saved.')
        return redirect('workstream-detail', slug=slug, pk=pk)
    return render(request, 'core/workstream_detail.html', {'slug': slug, 'item': item, 'form': form})


def validate_list(records, org, user):
    if not isinstance(records, list) or not 1 <= len(records) <= 200:
        raise ValidationError('Expected 1–200 workstreams.')
    seen = set()
    prepared = []
    for raw in records:
        if not isinstance(raw, dict):
            raise ValidationError('Invalid workstream.')
        key = raw.get('external_id', '')
        if not isinstance(key, str) or not re.fullmatch(r'[A-Z]{1,8}-[0-9]{2,5}', key) or key in seen:
            raise ValidationError('Missing, invalid or duplicate workstream ID.')
        seen.add(key)
        obj = Workstream(organization=org, portfolio_owner=user, external_id=key)
        fields = {}
        for field in EDIT:
            value = raw.get(field)
            if field == 'next_due':
                try:
                    value = date.fromisoformat(value) if value else None
                except (TypeError, ValueError):
                    raise ValidationError(f'{key}: invalid date.')
            elif not isinstance(value, str) or len(value) > 8000:
                raise ValidationError(f'{key}: invalid {field}.')
            fields[field] = value
        for kind in ('finance', 'diary'):
            value = raw.get(kind, [])
            if not isinstance(value, list) or len(value) > 100 or not all(isinstance(v, dict) and all(isinstance(k, str) and isinstance(x, str) and len(x) <= 4000 for k, x in v.items()) for v in value):
                raise ValidationError(f'{key}: invalid {kind}.')
            fields[kind] = value
        for record in fields['finance']:
            if set(record) != {'item', 'amount_type', 'currency', 'low', 'high', 'qualification', 'source'}:
                raise ValidationError(f'{key}: invalid finance record.')
            try:
                low, high = Decimal(record['low']), Decimal(record['high'])
                if not low.is_finite() or not high.is_finite() or low > high:
                    raise InvalidOperation()
            except InvalidOperation:
                raise ValidationError(f'{key}: invalid amount range.')
        for record in fields['diary']:
            if set(record) != {'date', 'time', 'event', 'status', 'qualification'}:
                raise ValidationError(f'{key}: invalid diary record.')
            try:
                date.fromisoformat(record['date'])
            except ValueError:
                raise ValidationError(f'{key}: invalid diary date.')
        for kind, model, field in [('tender', Tender, 'title'), ('lead', Lead, 'name')]:
            link = raw.get(kind)
            if link is not None:
                if not isinstance(link, dict) or not isinstance(link.get('pk'), int) or not isinstance(link.get('contains'), str) or not link['contains']:
                    raise ValidationError(f'{key}: invalid related {kind}.')
                related = model.objects.filter(organization=org, pk=link['pk'], **{field+'__icontains': link['contains']}).first()
                if related is None:
                    raise ValidationError(f'{key}: related {kind} could not be verified; no records imported.')
                fields[kind] = related
        for field, value in fields.items():
            setattr(obj, field, value)
        obj.full_clean(validate_unique=False, validate_constraints=False)
        prepared.append((key, fields))
    return prepared


@login_required
@never_cache
@require_http_methods(['GET', 'POST'])
def import_register(request, slug):
    member, current = private_records(request, slug)
    form = ImportForm(request.POST or None, request.FILES or None)
    preview = None
    if request.method == 'POST' and form.is_valid():
        try:
            upload = form.cleaned_data['dataset']
            if upload.size > MAX_BYTES:
                raise ValidationError('File exceeds size limit.')
            payload = json.loads(upload.read().decode('utf-8'))
            if not isinstance(payload, dict) or payload.get('schema') != 'softkom-workstreams-v1':
                raise ValidationError('Unsupported register format.')
            prepared = validate_list(payload.get('workstreams'), member.organization, request.user)
            existing_keys = set(current.values_list('external_id', flat=True))
            preview = [{'key': key, 'title': fields['title'], 'existing': key in existing_keys} for key, fields in prepared]
            if form.cleaned_data['apply']:
                created = 0
                with transaction.atomic():
                    for key, fields in prepared:
                        _, new = Workstream.objects.get_or_create(organization=member.organization, portfolio_owner=request.user, external_id=key, defaults=fields)
                        created += int(new)
                messages.success(request, f'Imported {created}; preserved {len(prepared)-created} existing workstreams. No underlying records changed.')
                return redirect('workstreams', slug=slug)
        except (ValidationError, ValueError, UnicodeError, TypeError) as exc:
            form.add_error(None, str(exc))
    return render(request, 'core/workstream_import.html', {'slug': slug, 'form': form, 'preview': preview})
