import hashlib
import hmac
import json
import time

from django.conf import settings
from django.core.exceptions import RequestDataTooBig, ValidationError
from django.core.validators import validate_email
from django.db import transaction
from django.http import JsonResponse
from django.utils.dateparse import parse_datetime
from django.views.decorators.csrf import csrf_exempt
from django.views.decorators.http import require_POST

from .models import IntakeEvent, Lead, Organization


def authentic(key, body, stamp, signature):
    try:
        timestamp = int(stamp)
    except (ValueError, TypeError):
        return False
    if not key or abs(time.time() - timestamp) > 300:
        return False
    expected = hmac.new(key.encode(), str(timestamp).encode() + b'.' + body, hashlib.sha256).hexdigest()
    return hmac.compare_digest(expected.encode(), signature.encode())


def signature_parts(request, provider):
    if provider == 'funnel':
        return request.headers.get('X-Softkom-Timestamp', ''), request.headers.get('X-Softkom-Signature', '')
    pairs = {}
    for part in request.headers.get('Calendly-Webhook-Signature', '').split(','):
        name, separator, value = part.strip().partition('=')
        if separator:
            pairs[name.strip()] = value.strip()
    return pairs.get('t', ''), pairs.get('v1', '')


def event_data(provider, data):
    if provider == 'funnel':
        return data['id'], data['email'], data['name'], data.get('company', ''), 'lead', None
    kind = data['event']
    if kind not in ('invitee.created', 'invitee.canceled'):
        return None
    payload = data['payload']
    scheduled_event = payload.get('scheduled_event') or {}
    raw_start = scheduled_event.get('start_time')
    scheduled_at = parse_datetime(raw_start) if raw_start else None
    return f"{kind}:{payload['uri']}", payload['email'], payload['name'], '', kind, scheduled_at


@csrf_exempt
@require_POST
def receive_event(request, slug, provider):
    keys = {'funnel': settings.FUNNEL_SIGNING_KEY, 'calendly': settings.CALENDLY_SIGNING_KEY}
    if provider not in keys:
        return JsonResponse({'error': 'Unknown integration.'}, status=404)
    try:
        body = request.body
    except RequestDataTooBig:
        return JsonResponse({'error': 'Payload too large.'}, status=413)
    if len(body) > 65536:
        return JsonResponse({'error': 'Payload too large.'}, status=413)
    stamp, signature = signature_parts(request, provider)
    if not authentic(keys[provider], body, stamp, signature):
        return JsonResponse({'error': 'Invalid signature.'}, status=403)
    try:
        values = event_data(provider, json.loads(body))
        if values is None:
            return JsonResponse({'accepted': True})
        external_id, email, name, company, kind, scheduled_at = values
        email = email.strip().lower()
        name, company = name.strip(), company.strip()
        validate_email(email)
        if not isinstance(external_id, str) or not external_id or len(external_id) > 200 or not name or len(email) > 254:
            raise ValueError()
    except (KeyError, TypeError, ValueError, AttributeError, ValidationError):
        return JsonResponse({'error': 'Invalid event.'}, status=400)
    if slug != settings.INTAKE_ORGANIZATION:
        return JsonResponse({'error': 'Unknown integration.'}, status=404)
    with transaction.atomic():
        organization = Organization.objects.select_for_update().filter(slug=slug).first()
        if not organization:
            return JsonResponse({'error': 'Unknown integration.'}, status=404)
        if IntakeEvent.objects.filter(organization=organization, provider=provider, external_id=external_id).exists():
            return JsonResponse({'accepted': True, 'duplicate': True})
        lead = Lead.objects.filter(organization=organization, email__iexact=email).order_by('pk').first()
        if not lead:
            lead = Lead.objects.create(organization=organization, email=email, name=name[:200], company=company[:200], source=provider)
        IntakeEvent.objects.create(
            organization=organization, provider=provider, external_id=external_id, kind=kind,
            lead=lead, scheduled_at=scheduled_at,
        )
        return JsonResponse({'accepted': True}, status=201)
