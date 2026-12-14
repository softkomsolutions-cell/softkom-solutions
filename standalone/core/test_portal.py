import hashlib
import hmac
import json
import tempfile
import time
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core import mail
from django.core.exceptions import ValidationError
from django.core.files.uploadedfile import SimpleUploadedFile
from django.core.management import call_command
from django.test import TestCase, override_settings
from django.urls import reverse
from django.utils import timezone

from .commercial import create_renewal, net_received
from .models import Document, Invoice, Lead, Membership, Order, Organization, Payment, ProjectSync, RecurringService, Service, Tender
from .workflow import record_payment, transition


class PortalTests(TestCase):
    def setUp(self):
        self.org = Organization.objects.create(name='Operations QA', slug='ops-qa')
        self.other = Organization.objects.create(name='Outside QA', slug='outside-qa')
        self.admin = self.member('operator', 'admin')
        self.customer = self.member('buyer', 'customer')
        self.partner = self.member('delivery', 'partner')
        self.outsider = self.member('outside', 'admin', self.other)
        self.service = Service.objects.create(organization=self.org, name='Site support', price_minor=80000)
        self.order = Order.objects.create(
            organization=self.org, customer=self.customer, scope='Site refresh',
            deposit_minor=40000, price_minor=80000, cost_minor=25000,
        )

    def member(self, username, role, organization=None):
        user = get_user_model().objects.create_user(username, email=f'{username}@example.test')
        return Membership.objects.create(user=user, role=role, organization=organization or self.org)

    def route(self, name, *parts):
        return reverse(name, args=[self.org.slug, *parts])

    def act(self, member, target, **fields):
        self.client.force_login(member.user)
        return self.client.post(self.route('transition', self.order.pk, 'transition', target), {
            'evidence': 'Verified in test', **fields,
        })

    def test_three_workspaces_and_financial_workflow(self):
        self.client.force_login(self.admin.user)
        self.assertContains(self.client.get('/'), 'Sales pipeline')
        response = self.client.post(self.route('quote'), {
            'customer': self.customer.pk, 'service': self.service.pk, 'scope': 'Added from catalogue',
            'deposit_minor': 40000, 'cost_minor': 25000,
        })
        self.assertEqual(response.status_code, 302)
        self.assertEqual(self.act(self.admin, 'issued').status_code, 302)
        self.assertEqual(self.act(self.customer, 'accepted').status_code, 302)
        self.assertContains(self.client.get(self.route('invoice', self.order.pk)), '800.00')
        self.assertEqual(self.client.post(self.route('order-action', self.order.pk, 'claim'), {
            'reference': 'CLIENT-EFT', 'amount_minor': 80000,
        }).status_code, 302)
        self.assertContains(self.act(self.admin, 'funded'), 'Verified funding required')
        self.assertEqual(self.client.post(self.route('order-action', self.order.pk, 'payment'), {
            'reference': 'BANK-EFT', 'amount_minor': 80000,
        }).status_code, 302)
        self.assertEqual(self.act(self.admin, 'funded').status_code, 302)
        self.assertEqual(self.act(self.admin, 'allocated', partner=self.partner.pk).status_code, 302)
        self.assertEqual(self.act(self.partner, 'in_progress').status_code, 302)
        partner_page = self.client.get(self.route('order-detail', self.order.pk))
        self.assertContains(partner_page, 'Project')
        self.assertNotContains(partner_page, '800.00')
        self.assertEqual(self.client.get(self.route('invoice', self.order.pk)).status_code, 403)
        self.assertEqual(self.client.post(self.route('order-action', self.order.pk, 'milestone'), {
            'title': 'Handover', 'due_on': '2027-01-15',
        }).status_code, 302)
        milestone = self.order.milestones.get()
        self.assertEqual(self.client.post(self.route('task-action', self.order.pk, milestone.pk, 'add'), {
            'title': 'Prepare handover',
        }).status_code, 302)
        self.assertContains(self.act(self.partner, 'qa'), 'Complete the project milestones')
        self.client.post(self.route('task-done', self.order.pk, milestone.pk, 'done', milestone.tasks.get().pk))
        self.client.post(self.route('task-action', self.order.pk, milestone.pk, 'complete'))
        with tempfile.TemporaryDirectory() as private_dir, override_settings(
            MEDIA_ROOT=private_dir, DOCUMENT_SCANNER='/usr/bin/true',
        ):
            file = SimpleUploadedFile('handover.pdf', b'%PDF-1.7\nQA data only\n')
            self.assertEqual(self.client.post(self.route('order-action', self.order.pk, 'upload'), {'file': file}).status_code, 302)
            document = self.order.documents.get()
            self.assertEqual(self.act(self.partner, 'qa').status_code, 302)
            self.assertContains(self.act(self.admin, 'delivered'), 'Approve the submitted deliverables')
            review = self.client.post(self.route('document-review', self.order.pk, document.pk, 'review'), {
                'decision': 'approved', 'notes': 'Checked file',
            })
            self.assertEqual(review.status_code, 302)
            self.client.force_login(self.customer.user)
            self.assertEqual(self.client.get(self.route('order-document', self.order.pk, document.pk)).status_code, 404)
            self.assertEqual(self.act(self.admin, 'delivered').status_code, 302)
            self.client.force_login(self.customer.user)
            response = self.client.get(self.route('order-document', self.order.pk, document.pk))
            self.assertEqual(response.status_code, 200)
            self.assertIn(b'QA data only', b''.join(response.streaming_content))
            response.close()
        self.assertEqual(self.act(self.admin, 'reconciled').status_code, 302)
        self.assertContains(self.act(self.admin, 'closed'), 'Record the partner settlement')
        self.assertEqual(self.client.post(self.route('order-action', self.order.pk, 'settlement'), {
            'reference': 'PARTNER-EFT',
        }).status_code, 302)
        self.assertEqual(self.act(self.admin, 'closed').status_code, 302)
        self.assertContains(self.client.get(self.route('report')), '550.00')
        self.assertEqual(ProjectSync.objects.count(), 1)
        call_command('run_operations_jobs')
        self.assertTrue(mail.outbox)

    def test_quote_revision_requires_fresh_acceptance(self):
        self.act(self.admin, 'issued')
        self.act(self.customer, 'accepted')
        self.client.force_login(self.admin.user)
        result = self.client.post(self.route('order-action', self.order.pk, 'revision'), {
            'scope': 'Updated scope', 'price_minor': 90000, 'deposit_minor': 40000,
            'cost_minor': 26000, 'evidence': 'More work',
        })
        self.assertEqual(result.status_code, 302)
        self.client.force_login(self.customer.user)
        self.assertEqual(self.client.get(self.route('order-detail', self.order.pk)).status_code, 404)
        self.act(self.admin, 'issued')
        self.assertEqual(self.order.versions.count(), 2)
        self.assertEqual(self.act(self.customer, 'accepted').status_code, 302)
        self.assertEqual(Invoice.objects.get(order=self.order).amount_minor, 90000)

    def test_private_tender_and_document_endpoint(self):
        tender = Tender.objects.create(organization=self.org, title='Confidential fixture')
        doc = Document.objects.create(tender=tender, uploaded_by=self.admin, name='private.pdf', blob='unused')
        for member in (self.customer, self.partner, self.outsider):
            self.client.force_login(member.user)
            self.assertIn(self.client.get(self.route('module-edit', 'tenders', tender.pk)).status_code, (403, 404))
            self.assertIn(self.client.get(self.route('tender-item', tender.pk, 'download', doc.pk)).status_code, (403, 404))
        self.client.force_login(self.admin.user)
        self.assertContains(self.client.get(self.route('module-edit', 'tenders', tender.pk)), tender.title)
        self.assertEqual(self.client.post(self.route('tender-action', tender.pk, 'item'), {
            'kind': 'requirement', 'title': 'Reference fixture', 'responsible': self.outsider.pk,
        }).status_code, 200)
        self.assertFalse(tender.items.exists())

    def test_refund_and_duplicate_payment(self):
        transition(self.order.pk, self.admin.user, 'issued', 'Scope')
        transition(self.order.pk, self.customer.user, 'accepted', 'Acceptance')
        payment = record_payment(self.order.pk, self.admin.user, 'BANK-SAME', 40000)
        self.assertEqual(record_payment(self.order.pk, self.admin.user, 'BANK-SAME', 40000).pk, payment.pk)
        self.assertEqual(Payment.objects.count(), 1)
        with self.assertRaises(ValidationError):
            record_payment(self.order.pk, self.admin.user, 'BANK-SAME', 50000)
        transition(self.order.pk, self.admin.user, 'funded', 'Verified receipt')
        self.client.force_login(self.admin.user)
        self.assertEqual(self.client.post(self.route('order-action', self.order.pk, 'refund'), {
            'payment': payment.pk, 'reference': 'REFUND-1', 'amount_minor': 40000,
        }).status_code, 302)
        self.order.refresh_from_db()
        self.assertEqual(self.order.state, 'accepted')
        self.assertEqual(net_received(self.order), 0)

    def test_renewal_is_replay_safe(self):
        recurring = RecurringService.objects.create(
            organization=self.org, customer=self.customer, service=self.service, scope='Recurring',
            cost_minor=10000, interval_days=30, next_due=timezone.localdate(),
        )
        self.assertEqual(create_renewal(recurring.pk).state, 'draft')
        self.assertIsNone(create_renewal(recurring.pk))

    @override_settings(FUNNEL_SIGNING_KEY='test-funnel-key', CALENDLY_SIGNING_KEY='test-calendly-key', INTAKE_ORGANIZATION='ops-qa')
    def test_signed_funnel_and_calendly_events(self):
        body = json.dumps({'id': 'wp-1', 'email': 'Buyer@example.test', 'name': 'Buyer'})
        stamp = str(int(time.time()))
        signature = hmac.new(b'test-funnel-key', f'{stamp}.{body}'.encode(), hashlib.sha256).hexdigest()

        def send(org='ops-qa', key=signature):
            return self.client.post(
                f'/api/integrations/{org}/funnel/', body, content_type='application/json',
                headers={'X-Softkom-Timestamp': stamp, 'X-Softkom-Signature': key},
            )
        self.assertEqual(send(key='invalid').status_code, 403)
        self.assertEqual(send(org='outside-qa').status_code, 404)
        self.assertEqual(send().status_code, 201)
        self.assertTrue(send().json()['duplicate'])
        calendly = json.dumps({
            'event': 'invitee.created', 'payload': {'uri': 'booking-1', 'email': 'buyer@example.test', 'name': 'Buyer'},
        })
        signature = hmac.new(b'test-calendly-key', f'{stamp}.{calendly}'.encode(), hashlib.sha256).hexdigest()
        response = self.client.post(
            '/api/integrations/ops-qa/calendly/', calendly, content_type='application/json',
            headers={'Calendly-Webhook-Signature': f't={stamp},v1={signature}'},
        )
        self.assertEqual(response.status_code, 201)
        self.assertEqual(Lead.objects.count(), 1)

    def test_pm_sender_contract(self):
        from core.dispatch import send_project
        self.act(self.admin, 'issued')
        self.act(self.customer, 'accepted')
        sync = ProjectSync.objects.get()
        with override_settings(PM_ENDPOINT='https://example.test/api/integration/events', PM_SIGNING_KEY='test-key-' * 4):
            with patch('core.dispatch.build_opener') as opener:
                opener.return_value.open.return_value.__enter__.return_value.read.return_value = b'{"status":"accepted"}'
                send_project(sync)
                request = opener.return_value.open.call_args.args[0]
                payload = json.loads(request.data)
                self.assertEqual(payload['type'], 'proposal.accepted')
                self.assertNotIn(self.customer.user.email, request.data.decode())
                expected = hmac.new(
                    b'test-key-' * 4, request.get_header('X-pm-timestamp').encode() + b'.' + request.data, hashlib.sha256,
                ).hexdigest()
                self.assertEqual(request.get_header('X-pm-signature'), expected)

    def test_scoped_membership_invitation(self):
        from django.core import mail

        self.client.force_login(self.customer.user)
        self.assertEqual(self.client.get(self.route('members')).status_code, 403)
        self.client.force_login(self.admin.user)
        self.assertContains(self.client.get(self.route('members')), 'Member access')
        result = self.client.post(self.route('members'), {
            'role': 'partner', 'first_name': 'New', 'last_name': 'Partner', 'email': 'new-partner@example.test',
        })
        self.assertEqual(result.status_code, 302)
        invited = Membership.objects.get(organization=self.org, user__email='new-partner@example.test')
        self.assertEqual(invited.role, 'partner')
        self.assertIn(invited.user.username, mail.outbox[-1].body)
        result = self.client.post(self.route('members'), {'member_id': invited.pk, 'active': 'no'})
        self.assertEqual(result.status_code, 302)
        invited.refresh_from_db()
        self.assertFalse(invited.active)

    def test_wordpress_snapshot_reconciles_existing_source_ids(self):
        from pathlib import Path
        from .models import IntakeEvent

        with tempfile.TemporaryDirectory() as temporary:
            snapshot = Path(temporary) / 'synthetic.json'
            snapshot.write_text(json.dumps({'leads': [
                {'id': 'wordpress:41', 'name': 'First', 'email': 'lead@example.test'},
                {'id': 'wordpress:42', 'name': 'Again', 'email': 'lead@example.test'},
            ]}))
            call_command('import_wordpress_snapshot', self.org.slug, snapshot)
            self.assertEqual(Lead.objects.count(), 0)
            for _ in range(2):
                call_command('import_wordpress_snapshot', self.org.slug, snapshot, apply=True)
            self.assertEqual(Lead.objects.count(), 1)
            self.assertEqual(IntakeEvent.objects.count(), 2)

    def test_local_pm_bridge_uses_signed_receiver(self):
        import sqlite3
        from pathlib import Path
        from core.dispatch import send_project

        self.act(self.admin, 'issued')
        self.act(self.customer, 'accepted')
        sync = ProjectSync.objects.get()
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            module = root / 'receiver.py'
            module.write_text(
                "import hashlib, hmac, json\n"
                "def initialize(db):\n"
                "    db.execute('CREATE TABLE IF NOT EXISTS events (id TEXT PRIMARY KEY)')\n"
                "def ingest(db, payload, stamp, signature, key):\n"
                "    expected = hmac.new(key.encode(), stamp.encode() + b'.' + payload, hashlib.sha256).hexdigest()\n"
                "    if not hmac.compare_digest(expected, signature):\n"
                "        raise PermissionError('Invalid event signature')\n"
                "    with db:\n"
                "        row = db.execute('INSERT OR IGNORE INTO events VALUES (?)', (json.loads(payload)['event_id'],))\n"
                "    return {'status': 'accepted' if row.rowcount else 'duplicate'}\n"
            )
            database = root / 'pm.sqlite3'
            with override_settings(
                PM_LOCAL_RECEIVER=str(module), PM_LOCAL_DATABASE=str(database), PM_SIGNING_KEY='local-fixture-' * 4,
            ):
                send_project(sync)
                send_project(sync)
            with sqlite3.connect(database) as connection:
                self.assertEqual(connection.execute('SELECT COUNT(*) FROM events').fetchone()[0], 1)
