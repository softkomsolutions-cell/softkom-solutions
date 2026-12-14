import json
from pathlib import Path

from django.core.exceptions import ValidationError
from django.core.management.base import BaseCommand, CommandError
from django.core.validators import validate_email
from django.db import transaction

from core.models import IntakeEvent, Lead, Organization


class Command(BaseCommand):
    help = 'Reconcile a private WordPress lead snapshot. Default mode validates without writing.'

    def add_arguments(self, parser):
        parser.add_argument('organization')
        parser.add_argument('snapshot', type=Path)
        parser.add_argument('--apply', action='store_true')

    def handle(self, organization, snapshot, apply, **options):
        try:
            snapshot_data = json.loads(snapshot.read_text(encoding='utf-8'))
            rows = snapshot_data['leads']
            if not isinstance(rows, list):
                raise ValueError
        except (OSError, ValueError, KeyError, TypeError) as exc:
            raise CommandError('The WordPress lead snapshot could not be read.') from exc
        normalized = {}
        invalid = 0
        for row in rows:
            try:
                source_id = row['id']
                email = row['email'].strip().lower()
                name = row['name'].strip()
                company = row.get('company', '').strip()
                if not source_id.startswith('wordpress:') or len(source_id) > 200 or len(email) > 254 or not name:
                    raise ValueError
                validate_email(email)
            except (AttributeError, TypeError, KeyError, ValueError, ValidationError):
                invalid += 1
                continue
            normalized[source_id] = (email, name[:200], company[:200])
        with transaction.atomic():
            organization = Organization.objects.select_for_update().filter(slug=organization).first()
            if organization is None:
                raise CommandError('The requested organization does not exist.')
            existing_ids = set(IntakeEvent.objects.filter(
                organization=organization, provider='funnel',
            ).values_list('external_id', flat=True))
            pending = normalized.keys() - existing_ids
            new_leads = 0
            if apply:
                for identifier in sorted(pending):
                    email, name, company = normalized[identifier]
                    lead = Lead.objects.filter(organization=organization, email__iexact=email).order_by('pk').first()
                    if lead is None:
                        lead = Lead.objects.create(
                            organization=organization, name=name, email=email, company=company, source='funnel',
                        )
                        new_leads += 1
                    IntakeEvent.objects.create(
                        organization=organization, provider='funnel', external_id=identifier, lead=lead, kind='lead',
                    )
        verb = 'Imported' if apply else 'Pending'
        self.stdout.write(
            f'{verb} events: {len(pending)}. Already recorded: {len(normalized) - len(pending)}. '
            f'New CRM records: {new_leads}. Skipped: {snapshot_data.get("skipped", 0) + invalid}.'
        )
