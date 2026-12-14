import json
from pathlib import Path

from django.core.exceptions import ValidationError
from django.core.files import File
from django.core.management.base import BaseCommand, CommandError
from django.db import transaction
from django.utils.dateparse import parse_date, parse_datetime

from core.documents import save_document
from core.models import Membership, Tender, TenderItem


class Command(BaseCommand):
    help = 'Validate or import a confidential opportunity from a private JSON file.'

    def add_arguments(self, parser):
        parser.add_argument('organization')
        parser.add_argument('operator')
        parser.add_argument('input', type=Path)
        parser.add_argument('--apply', action='store_true')

    def handle(self, organization, operator, input, apply, **options):
        member = Membership.objects.filter(
            organization__slug=organization, user__username=operator, active=True, role='admin',
        ).first()
        if not member:
            raise CommandError('An active organization administrator is required.')
        try:
            data = json.loads(input.read_text(encoding='utf-8'))
            deadline = parse_datetime(data['deadline']) if data.get('deadline') else None
            if data.get('deadline') and (deadline is None or deadline.tzinfo is None):
                raise ValueError()
            tender = Tender(
                organization=member.organization, title=data['title'].strip(), deadline=deadline,
                requirements=data.get('requirements', ''), progress=data.get('progress', ''),
            )
            tender.full_clean()
            items = []
            for entry in data.get('items', []):
                due_on = parse_date(entry['due_on']) if entry.get('due_on') else None
                if entry.get('due_on') and due_on is None:
                    raise ValueError()
                responsible = None
                if entry.get('responsible'):
                    responsible = Membership.objects.get(
                        organization=member.organization, user__username=entry['responsible'], active=True, role='admin',
                    )
                item = TenderItem(
                    tender=tender, kind=entry['kind'], title=entry['title'], due_on=due_on,
                    notes=entry.get('notes', ''), responsible=responsible,
                )
                item.clean_fields(exclude={'tender'})
                items.append(item)
            documents = [Path(item) for item in data.get('documents', [])]
            if any(not path.is_absolute() or not path.is_file() for path in documents):
                raise ValueError()
        except (AttributeError, KeyError, OSError, TypeError, ValueError, ValidationError, Membership.DoesNotExist) as exc:
            raise CommandError('The private opportunity file contains invalid or unavailable fields.') from exc
        if not apply:
            self.stdout.write(f'Validated one opportunity, {len(items)} submission items and {len(documents)} document paths.')
            return
        stored = []
        try:
            with transaction.atomic():
                Membership.objects.select_for_update().get(pk=member.pk)
                if Tender.objects.filter(organization=member.organization, title=tender.title).exists():
                    raise CommandError('This opportunity already exists. Edit it in the administrator workspace.')
                tender.save()
                TenderItem.objects.bulk_create(items)
                for path in documents:
                    with path.open('rb') as source:
                        stored.append(save_document(File(source, name=path.name), member, tender=tender))
        except Exception:
            for document in stored:
                document.blob.delete(save=False)
            raise
        self.stdout.write(f'Imported private opportunity #{tender.pk}.')
