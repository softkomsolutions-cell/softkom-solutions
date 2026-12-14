from django.conf import settings
from django.core.exceptions import ValidationError
from django.core.management.base import BaseCommand, CommandError
from django.utils import timezone

from core.commercial import create_renewal
from core.dispatch import drain, send_notice, send_project
from core.models import EmailNotice, ProjectSync, RecurringService


class Command(BaseCommand):
    help = 'Generate due renewal drafts and dispatch queued email and PM Hub events.'

    def handle(self, *args, **options):
        errors = 0
        due = RecurringService.objects.filter(active=True, next_due__lte=timezone.localdate()).order_by('next_due')
        for recurring_id in list(due.values_list('pk', flat=True)[:100]):
            try:
                create_renewal(recurring_id)
            except ValidationError as exc:
                self.stderr.write(f'Renewal {recurring_id}: {exc.messages[0]}')
                errors += 1
        sent, failed = drain(EmailNotice.objects.all(), 'sent_at', send_notice, 50)
        self.stdout.write(f'Email accepted by backend: {sent}. Failed: {failed}.')
        errors += failed
        if settings.PM_ENDPOINT or settings.PM_LOCAL_RECEIVER:
            synced, failed = drain(ProjectSync.objects.all(), 'synced_at', send_project, 50)
            self.stdout.write(f'PM Hub events acknowledged: {synced}. Failed: {failed}.')
            errors += failed
        if errors:
            raise CommandError('Some operations jobs need attention. Unsent events remain queued.')
