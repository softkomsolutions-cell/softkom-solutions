import hashlib
import hmac
import importlib.util
import json
import sqlite3
import time
from contextlib import closing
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
    if len(settings.PM_SIGNING_KEY) < 32:
        raise ValueError('The PM Hub signing key is invalid.')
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
    if settings.PM_LOCAL_RECEIVER:
        reply = send_local_project(payload, stamp, signature)
    else:
        endpoint = urlsplit(settings.PM_ENDPOINT)
        if endpoint.scheme != 'https' or not endpoint.hostname:
            raise ValueError('The PM Hub endpoint is invalid.')
        request = Request(settings.PM_ENDPOINT, data=payload, headers={
            'Content-Type': 'application/json', 'X-PM-Timestamp': stamp, 'X-PM-Signature': signature,
        })
        with build_opener(NoRedirect).open(request, timeout=10) as response:
            reply = json.loads(response.read(4096))
    if reply.get('status') not in ('accepted', 'duplicate'):
        raise ValueError('PM Hub did not acknowledge the event.')


def send_local_project(payload, stamp, signature):
    if not settings.PM_LOCAL_DATABASE:
        raise ValueError('The local PM Hub database is not configured.')
    spec = importlib.util.spec_from_file_location('softkom_pm_hub_receiver', settings.PM_LOCAL_RECEIVER)
    if spec is None or spec.loader is None:
        raise ValueError('The local PM Hub receiver could not be loaded.')
    receiver = importlib.util.module_from_spec(spec)
    try:
        spec.loader.exec_module(receiver)
        with closing(sqlite3.connect(settings.PM_LOCAL_DATABASE, timeout=10)) as connection:
            receiver.initialize(connection)
            return receiver.ingest(connection, payload, stamp, signature, settings.PM_SIGNING_KEY)
    except (sqlite3.Error, ImportError, AttributeError) as exc:
        raise ValueError('The local PM Hub is unavailable.') from exc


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
