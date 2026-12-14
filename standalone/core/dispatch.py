import hashlib
import hmac
import json
import time
from urllib.error import URLError
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener

from django.conf import settings
from django.core.mail import send_mail
from django.db import connection, transaction
from django.utils import timezone


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def send_project(sync):
    endpoint = urlsplit(settings.PM_ENDPOINT)
    if endpoint.scheme != 'https' or not endpoint.hostname or len(settings.PM_SIGNING_KEY) < 32:
        raise ValueError('The PM Hub endpoint or signing key is invalid.')
    order = sync.event.order
    project_id = f'operations:{order.organization.slug}:{order.pk}'
    payload = json.dumps({
        'type': 'proposal.accepted',
        'event_id': project_id + ':accepted',
        'project_id': project_id,
        'title': f'Softkom order #{order.pk}',
    }).encode()
    stamp = str(int(time.time()))
    signature = hmac.new(settings.PM_SIGNING_KEY.encode(), stamp.encode() + b'.' + payload, hashlib.sha256).hexdigest()
    request = Request(settings.PM_ENDPOINT, data=payload, headers={
        'Content-Type': 'application/json', 'X-PM-Timestamp': stamp, 'X-PM-Signature': signature,
    })
    with build_opener(NoRedirect).open(request, timeout=10) as response:
        reply = json.loads(response.read(4096))
    if reply.get('status') not in ('accepted', 'duplicate'):
        raise ValueError('PM Hub did not acknowledge the event.')


def send_notice(notice):
    event = notice.order_event
    order = event.order
    url = f'{settings.SITE_URL}/work/{order.organization.slug}/orders/{order.pk}/'
    if send_mail(
        f'Softkom Operations update for order #{order.pk}',
        f'An order has been updated. Sign in to see the details:\n\n{url}',
        settings.DEFAULT_FROM_EMAIL, [notice.recipient],
    ) != 1:
        raise OSError('The email backend did not accept the message.')


def drain(queue, completed_field, send, batch_size):
    attempted = []
    failed = 0
    for _ in range(batch_size):
        with transaction.atomic():
            rows = queue.select_for_update(skip_locked=connection.features.has_select_for_update_skip_locked)
            entry = rows.filter(**{f'{completed_field}__isnull': True}).exclude(pk__in=attempted).order_by('attempts', 'pk').first()
            if entry is None:
                break
            attempted.append(entry.pk)
            entry.attempts += 1
            try:
                send(entry)
            except (OSError, URLError, ValueError):
                failed += 1
            else:
                setattr(entry, completed_field, timezone.now())
            entry.save(update_fields=['attempts', completed_field])
    return len(attempted) - failed, failed
