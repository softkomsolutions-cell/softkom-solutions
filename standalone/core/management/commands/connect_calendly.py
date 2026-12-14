import json
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request, build_opener

from django.conf import settings
from django.core.management.base import BaseCommand, CommandError

from core.dispatch import NoRedirect


class Command(BaseCommand):
    help = 'Check or register the authenticated Calendly user’s booking notifications.'

    def add_arguments(self, parser):
        parser.add_argument('token_file', type=Path)
        parser.add_argument('--apply', action='store_true')

    def handle(self, token_file, apply, **options):
        try:
            if token_file.stat().st_mode & 0o077:
                raise CommandError('Restrict the Calendly token file to its owner before use.')
            token = token_file.read_text(encoding='utf-8').strip()
        except OSError as exc:
            raise CommandError('The private Calendly token file is unavailable.') from exc
        if not token or not settings.INTAKE_ORGANIZATION:
            raise CommandError('A private token and the target Operations organization are required.')
        url = f'{settings.SITE_URL}/api/integrations/{settings.INTAKE_ORGANIZATION}/calendly/'
        if urlsplit(url).scheme != 'https' or len(settings.CALENDLY_SIGNING_KEY) < 32:
            raise CommandError('Configure the HTTPS callback and a private signing key first.')
        api = build_opener(NoRedirect)

        def request(path, payload=None):
            body = json.dumps(payload).encode() if payload else None
            req = Request('https://api.calendly.com' + path, data=body, headers={
                'Authorization': f'Bearer {token}', 'Content-Type': 'application/json',
            })
            try:
                with api.open(req, timeout=20) as response:
                    return json.load(response)
            except HTTPError as exc:
                raise CommandError(f'Calendly returned HTTP {exc.code} for this account.') from exc
            except (URLError, ValueError, OSError) as exc:
                raise CommandError('Calendly could not be reached or did not return JSON.') from exc

        me = request('/users/me')['resource']
        scope = {'organization': me['current_organization'], 'user': me['uri'], 'scope': 'user'}
        existing = request('/webhook_subscriptions?' + urlencode(scope))
        if any(item.get('callback_url') == url for item in existing.get('collection', [])):
            self.stdout.write('This user already has a webhook for the Operations callback.')
            return
        if not apply:
            self.stdout.write('Calendly account and user-scoped booking callback verified. No subscription created.')
            return
        created = request('/webhook_subscriptions', {
            **scope, 'url': url, 'events': ['invitee.created', 'invitee.canceled'],
            'signing_key': settings.CALENDLY_SIGNING_KEY,
        })
        if created.get('resource', {}).get('state') != 'active':
            raise CommandError('Calendly did not confirm an active subscription.')
        self.stdout.write('The user-scoped booking notification subscription is active.')
