from decimal import Decimal

from django.contrib import messages
from django.contrib.auth.decorators import login_required
from django.core.exceptions import PermissionDenied, ValidationError
from django.db import IntegrityError, transaction
from django.db.models import Count, Sum
from django.http import Http404
from django.shortcuts import get_object_or_404, redirect, render
from django.urls import reverse
from django.views.decorators.http import require_http_methods

from . import forms
from .commercial import net_received, record_refund, revise_quote, settle_order
from .documents import download, save_document
from .models import (
    Document, IntakeEvent, Lead, Membership, Milestone, Order, PartnerProfile, PaymentClaim, RecurringService,
    Service, Task, Tender, TenderItem,
)
from .workflow import EDGES, record_payment, transition

MODULES = {
    'leads': ('Sales pipeline', Lead, forms.LeadForm, ('name', 'company', 'get_status_display')),
    'services': ('Service catalogue', Service, forms.ServiceForm, ('name', 'currency', 'price_minor', 'active')),
    'partners': ('Partner recruitment', PartnerProfile, forms.PartnerForm, ('name', 'email', 'get_status_display')),
    'recurring': ('Recurring services', RecurringService, forms.RecurringForm, ('customer', 'service', 'next_due', 'active')),
    'tenders': ('Tenders and RFPs', Tender, forms.TenderForm, ('title', 'deadline', 'get_status_display')),
}


def membership(request, slug, *, admin=False):
    member = get_object_or_404(
        Membership.objects.select_related('organization'), user=request.user, active=True, organization__slug=slug,
    )
    if admin and member.role != Membership.Role.ADMIN:
        raise PermissionDenied()
    return member


def visible_orders(member):
    orders = Order.objects.filter(organization=member.organization)
    if member.role == Membership.Role.CUSTOMER:
        return orders.filter(customer=member).exclude(state=Order.State.DRAFT)
    if member.role == Membership.Role.PARTNER:
        return orders.filter(partner=member)
    if member.role != Membership.Role.ADMIN:
        raise PermissionDenied()
    return orders


def display_amount(amount):
    return f'{Decimal(amount) / 100:,.2f}'


def page_form(request, title, form, callback, location):
    if request.method == 'POST' and form.is_valid():
        try:
            with transaction.atomic():
                callback(**form.cleaned_data)
        except ValidationError as exc:
            for error in exc.messages:
                form.add_error(None, error)
        except IntegrityError:
            form.add_error(None, 'This change conflicts with an existing record. Refresh and try again.')
        else:
            messages.success(request, 'Changes saved.')
            return redirect(location)
    return render(request, 'core/form.html', {'title': title, 'form': form, 'back': location})


@login_required
@require_http_methods(['GET', 'POST'])
def module(request, slug, section, pk=None):
    member = membership(request, slug, admin=True)
    if section not in MODULES:
        raise Http404()
    title, model, form_class, fields = MODULES[section]
    records = model.objects.filter(organization=member.organization).order_by('-pk')
    record = get_object_or_404(records, pk=pk) if pk is not None else None
    form = form_class(request.POST if request.method == 'POST' else None, organization=member.organization, instance=record)
    if request.method == 'POST':
        return page_form(
            request, title, form, lambda **_: form.save(),
            reverse('module', args=[slug, section]) if record is None else request.path,
        )
    rows = [{
        'url': reverse('module-edit', args=[slug, section, item.pk]),
        'values': [getattr(item, field)() if callable(getattr(item, field)) else getattr(item, field) for field in fields],
    } for item in records[:200]]
    context = {'title': title, 'rows': rows, 'record': record, 'form': form, 'slug': slug, 'section': section}
    if section == 'tenders' and record:
        context.update(items=record.items.select_related('responsible').all(), documents=record.documents.all())
    if section == 'leads' and record:
        context['intake'] = record.intakeevent_set.order_by('-created_at')
    return render(request, 'core/module.html', context)


@login_required
@require_http_methods(['GET', 'POST'])
def quote(request, slug):
    member = membership(request, slug, admin=True)
    form = forms.QuoteForm(request.POST if request.method == 'POST' else None, organization=member.organization)

    def create(customer, service, scope, deposit_minor, cost_minor):
        Order.objects.create(
            organization=member.organization, customer=customer, currency=service.currency,
            scope=f'{service.name}: {scope}', price_minor=service.price_minor,
            deposit_minor=deposit_minor, cost_minor=cost_minor,
        )

    return page_form(request, 'New quotation', form, create, reverse('workspace'))


@login_required
def report(request, slug):
    member = membership(request, slug, admin=True)
    org = member.organization
    orders = visible_orders(member)
    realized = orders.filter(state__in=[Order.State.RECONCILED, Order.State.CLOSED])
    aggregates = realized.values('currency').annotate(revenue=Sum('price_minor'), cost=Sum('cost_minor')).order_by('currency')
    finance = [{
        'currency': row['currency'], 'revenue': display_amount(row['revenue']), 'cost': display_amount(row['cost']),
        'margin': display_amount(row['revenue'] - row['cost']),
    } for row in aggregates]
    return render(request, 'core/report.html', {
        'organization': org,
        'pipeline': Lead.objects.filter(organization=org).values('status').annotate(count=Count('pk')).order_by('status'),
        'orders': orders.values('state').annotate(count=Count('pk')).order_by('state'),
        'bookings': IntakeEvent.objects.filter(organization=org, provider='calendly', kind='invitee.created').count(),
        'cancellations': IntakeEvent.objects.filter(organization=org, provider='calendly', kind='invitee.canceled').count(),
        'finance': finance,
    })


@login_required
def order_detail(request, slug, pk):
    member = membership(request, slug)
    order = get_object_or_404(visible_orders(member), pk=pk)
    actions = [Order.State(target) for (source, target), role in EDGES.items() if source == order.state and role == member.role]
    docs = order.documents.order_by('-pk')
    if member.role == Membership.Role.CUSTOMER:
        docs = docs.filter(deliverable=True, review=Document.Review.APPROVED) if order.state in (
            Order.State.DELIVERED, Order.State.RECONCILED, Order.State.CLOSED,
        ) else docs.none()
    elif member.role == Membership.Role.PARTNER:
        docs = docs.filter(deliverable=True)
    context = {
        'order': order, 'member': member, 'slug': slug, 'actions': actions, 'documents': docs,
        'milestones': order.milestones.prefetch_related('tasks').order_by('due_on', 'pk'),
        'can_upload': member.role == 'partner' and order.state == Order.State.IN_PROGRESS,
        'can_plan': member.role in ('admin', 'partner') and order.state in (Order.State.ALLOCATED, Order.State.IN_PROGRESS),
    }
    if member.role != 'partner':
        context['payment_claims'] = order.payment_claims.order_by('-pk')
        context['can_claim'] = member.role == 'customer' and order.state in (
            Order.State.ACCEPTED, Order.State.FUNDED, Order.State.ALLOCATED,
            Order.State.IN_PROGRESS, Order.State.QA, Order.State.DELIVERED,
        )
        context.update(price=display_amount(order.price_minor), received=display_amount(net_received(order)))
        if order.state not in (Order.State.DRAFT, Order.State.ISSUED, Order.State.CANCELLED):
            context['invoice'] = getattr(order, 'invoice', None)
    if member.role != 'customer':
        settlement = getattr(order, 'settlement', None)
        context['settlement'] = settlement
        if settlement:
            context['settlement_amount'] = display_amount(settlement.amount_minor)
    if member.role == 'admin':
        context.update(
            events=order.events.order_by('-pk'),
            revision_allowed=order.state in (Order.State.DRAFT, Order.State.ISSUED, Order.State.ACCEPTED) and not order.payments.exists(),
            payment_allowed=order.state in (Order.State.ACCEPTED, Order.State.FUNDED, Order.State.ALLOCATED, Order.State.IN_PROGRESS, Order.State.QA, Order.State.DELIVERED),
            refund_allowed=order.state in (Order.State.ACCEPTED, Order.State.FUNDED, Order.State.CANCELLED) and order.payments.exists(),
        )
    return render(request, 'core/order.html', context)


@login_required
@require_http_methods(['GET', 'POST'])
def order_action(request, slug, pk, action, target=None):
    member = membership(request, slug)
    order = get_object_or_404(visible_orders(member), pk=pk)
    data = request.POST if request.method == 'POST' else None
    actor = request.user
    back = reverse('order-detail', args=[slug, pk])

    if action == 'transition':
        if EDGES.get((order.state, target)) != member.role:
            raise PermissionDenied()
        form = forms.TransitionForm(data, organization=member.organization, target=target)
        callback = lambda evidence, partner=None: transition(pk, actor, target, evidence, partner.pk if partner else None)
        return page_form(request, Order.State(target).label, form, callback, back)

    if action == 'upload':
        if member.role != 'partner' or order.state != Order.State.IN_PROGRESS:
            raise PermissionDenied()
        form = forms.UploadForm(data, request.FILES)

        def submit(file):
            locked = get_object_or_404(visible_orders(member).select_for_update(), pk=pk, state=Order.State.IN_PROGRESS)
            document = save_document(file, member, order=locked)
            locked.documents.filter(
                deliverable=True, name=document.name, review__in=[Document.Review.PENDING, Document.Review.CHANGES],
            ).exclude(pk=document.pk).update(review=Document.Review.SUPERSEDED)

        return page_form(request, 'Submit deliverable', form, submit, back)

    if action == 'milestone':
        if member.role not in ('admin', 'partner'):
            raise PermissionDenied()

        def add_milestone(**values):
            locked = get_object_or_404(visible_orders(member).select_for_update(), pk=pk, state__in=['allocated', 'in_progress'])
            Milestone.objects.create(order=locked, **values)

        return page_form(request, 'Add milestone', forms.MilestoneForm(data), add_milestone, back)

    if action == 'claim':
        if member.role != 'customer':
            raise PermissionDenied()

        def submit_claim(reference, amount_minor):
            locked = get_object_or_404(
                visible_orders(member).select_for_update(), pk=pk,
                state__in=['accepted', 'funded', 'allocated', 'in_progress', 'qa', 'delivered'],
            )
            claim, _ = PaymentClaim.objects.get_or_create(
                order=locked, reference=reference, defaults={'amount_minor': amount_minor},
            )
            if claim.amount_minor != amount_minor:
                raise ValidationError('This reference was submitted with a different amount.')

        return page_form(request, 'Submit payment reference', forms.PaymentForm(data), submit_claim, back)
    if member.role != 'admin':
        raise PermissionDenied()
    choices = {
        'payment': ('Verify customer payment', forms.PaymentForm(data), lambda **values: record_payment(pk, actor, **values)),
        'revision': (
            'Revise quotation',
            forms.RevisionForm(data, initial={key: getattr(order, key) for key in ('scope', 'price_minor', 'deposit_minor', 'cost_minor')}),
            lambda **values: revise_quote(pk, actor, **values),
        ),
        'refund': (
            'Record verified refund', forms.RefundForm(data, order=order),
            lambda payment, **values: record_refund(pk, actor, payment.pk, **values),
        ),
        'settlement': ('Record partner settlement', forms.ReferenceForm(data), lambda **values: settle_order(pk, actor, **values)),
    }
    if action not in choices:
        raise Http404()
    title, form, callback = choices[action]
    return page_form(request, title, form, callback, back)


@login_required
@require_http_methods(['GET', 'POST'])
def task_action(request, slug, pk, milestone_id, action, task_id=None):
    member = membership(request, slug)
    if member.role not in ('admin', 'partner'):
        raise PermissionDenied()
    back = reverse('order-detail', args=[slug, pk])
    get_object_or_404(visible_orders(member), pk=pk, state__in=['allocated', 'in_progress'])

    def locked_milestone():
        order = get_object_or_404(visible_orders(member).select_for_update(), pk=pk, state__in=['allocated', 'in_progress'])
        return get_object_or_404(order.milestones, pk=milestone_id)

    if action == 'add':
        def add_task(title):
            milestone = locked_milestone()
            if milestone.completed:
                raise ValidationError('Completed milestones cannot receive new tasks.')
            Task.objects.create(milestone=milestone, title=title)
        return page_form(request, 'Add task', forms.TaskForm(request.POST if request.method == 'POST' else None), add_task, back)

    if request.method != 'POST':
        raise Http404()
    with transaction.atomic():
        milestone = locked_milestone()
        if action == 'complete':
            if milestone.tasks.filter(completed=False).exists():
                messages.error(request, 'Complete the milestone tasks first.')
            else:
                milestone.completed = True
                milestone.save(update_fields=['completed'])
        elif action == 'done' and task_id is not None:
            task = get_object_or_404(milestone.tasks, pk=task_id)
            task.completed = True
            task.save(update_fields=['completed'])
        else:
            raise Http404()
    return redirect(back)


@login_required
@require_http_methods(['GET', 'POST'])
def order_document(request, slug, pk, document_id, mode='download'):
    member = membership(request, slug)
    order = get_object_or_404(visible_orders(member), pk=pk)
    documents = order.documents.all()
    if member.role == 'partner':
        documents = documents.filter(deliverable=True)
    if member.role == 'customer':
        if order.state not in (Order.State.DELIVERED, Order.State.RECONCILED, Order.State.CLOSED):
            raise Http404()
        documents = documents.filter(deliverable=True, review=Document.Review.APPROVED)
    document = get_object_or_404(documents, pk=document_id)
    if mode == 'download' and request.method == 'GET':
        return download(document)
    if mode != 'review' or member.role != 'admin' or not document.deliverable:
        raise PermissionDenied()

    def review(decision, notes):
        locked = get_object_or_404(visible_orders(member).select_for_update(), pk=pk, state=Order.State.QA)
        clean = get_object_or_404(locked.documents.exclude(review=Document.Review.SUPERSEDED), pk=document_id)
        clean.review, clean.review_notes = decision, notes
        clean.save(update_fields=['review', 'review_notes'])

    form = forms.ReviewForm(request.POST if request.method == 'POST' else None)
    return page_form(request, 'Review deliverable', form, review, reverse('order-detail', args=[slug, pk]))


@login_required
@require_http_methods(['GET', 'POST'])
def tender_action(request, slug, pk, action, item_id=None):
    member = membership(request, slug, admin=True)
    tender = get_object_or_404(Tender, pk=pk, organization=member.organization)
    data = request.POST if request.method == 'POST' else None
    back = reverse('module-edit', args=[slug, 'tenders', pk])
    if action == 'download' and request.method == 'GET':
        return download(get_object_or_404(tender.documents, pk=item_id))
    if action == 'upload':
        return page_form(request, 'Upload tender document', forms.UploadForm(data, request.FILES), lambda file: save_document(file, member, tender=tender), back)
    if action == 'item':
        instance = get_object_or_404(tender.items, pk=item_id) if item_id is not None else TenderItem(tender=tender)
        form = forms.TenderItemForm(data, organization=member.organization, instance=instance)
        return page_form(request, 'Tender submission item', form, lambda **_: form.save(), back)
    raise Http404()


@login_required
def invoice_detail(request, slug, pk):
    member = membership(request, slug)
    if member.role == 'partner':
        raise PermissionDenied()
    order = get_object_or_404(
        visible_orders(member).exclude(state__in=['draft', 'issued', 'cancelled']).select_related('organization', 'customer__user'),
        pk=pk,
    )
    invoice = getattr(order, 'invoice', None)
    if invoice is None:
        raise Http404()
    received = net_received(order)
    response = render(request, 'core/invoice.html', {
        'order': order, 'invoice': invoice, 'slug': slug, 'amount': display_amount(invoice.amount_minor),
        'received': display_amount(received), 'balance': display_amount(invoice.amount_minor - received),
    })
    response['Cache-Control'] = 'private, no-store'
    return response


@login_required
@require_http_methods(['GET', 'POST'])
def members(request, slug):
    import secrets

    from django.conf import settings
    from django.contrib.auth import get_user_model
    from django.contrib.auth.tokens import default_token_generator
    from django.core.mail import send_mail
    from django.utils.encoding import force_bytes
    from django.utils.http import urlsafe_base64_encode

    member = membership(request, slug, admin=True)
    organization = member.organization
    candidates = Membership.objects.filter(
        organization=organization, role__in=[Membership.Role.CUSTOMER, Membership.Role.PARTNER],
    ).select_related('user').order_by('role', 'user__first_name', 'pk')
    form = forms.WorkspaceInvitationForm(request.POST if request.method == 'POST' else None)
    if request.method == 'POST' and 'member_id' in request.POST:
        identifier = request.POST.get('member_id', '')
        if not identifier.isascii() or not identifier.isdigit() or len(identifier) > 18:
            raise Http404()
        target = get_object_or_404(candidates, pk=int(identifier))
        target.active = request.POST.get('active') == 'yes'
        target.save(update_fields=['active'])
        messages.success(request, 'Workspace access updated.')
        return redirect('members', slug=slug)
    if request.method == 'POST' and form.is_valid():
        data = form.cleaned_data
        with transaction.atomic():
            type(organization).objects.select_for_update().get(pk=organization.pk)
            prior = candidates.filter(user__email__iexact=data['email']).first()
            if prior and (not prior.active or prior.role != data['role']):
                form.add_error('email', 'Use the existing workspace membership to review access for this address.')
            elif prior:
                invited = prior.user
                new_account = False
            else:
                user_model = get_user_model()
                invited = user_model.objects.create_user(
                    username=f"operations-{secrets.token_hex(10)}", email=data['email'],
                    first_name=data['first_name'], last_name=data['last_name'],
                    password=secrets.token_urlsafe(48),
                )
                Membership.objects.create(organization=organization, user=invited, role=data['role'])
                new_account = True
        if not form.errors:
            path = reverse('password_reset_confirm', kwargs={
                'uidb64': urlsafe_base64_encode(force_bytes(invited.pk)),
                'token': default_token_generator.make_token(invited),
            })
            try:
                sent = send_mail(
                    f'{organization.name} workspace access',
                    f'Sign-in ID: {invited.get_username()}\n\nSet your password: {settings.SITE_URL}{path}',
                    settings.DEFAULT_FROM_EMAIL, [invited.email],
                )
            except OSError:
                sent = 0
            if sent:
                messages.success(request, 'Workspace setup instructions sent.')
            else:
                note = 'Membership created.' if new_account else 'Membership is active.'
                messages.error(request, f'{note} The email relay could not deliver setup instructions. Retry the invitation.')
            return redirect('members', slug=slug)
    response = render(request, 'core/members.html', {'members': candidates, 'form': form})
    response['Cache-Control'] = 'private, no-store'
    return response
