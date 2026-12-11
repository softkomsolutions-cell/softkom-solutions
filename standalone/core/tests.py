from django.test import TestCase
from django.contrib.auth import get_user_model
from django.core.exceptions import PermissionDenied, ValidationError
from .models import Organization, Membership, Order
from .workflow import transition, record_payment

class WorkflowTests(TestCase):
    def setUp(self):
        self.org = Organization.objects.create(name='Test',slug='test')
        self.other = Organization.objects.create(name='Other',slug='other')
        self.admin = self.member('admin','admin')
        self.customer = self.member('customer','customer')
        self.partner = self.member('partner','partner')
        self.outsider = self.member('outsider','admin',self.other)
        self.order = Order.objects.create(organization=self.org,customer=self.customer,scope='Website',price_minor=100000,deposit_minor=50000,cost_minor=30000)
    def member(self,name,role,org=None):
        user = get_user_model().objects.create_user(username=name)
        return Membership.objects.create(organization=org or self.org,user=user,role=role)
    def step(self,member,state,**kwargs):
        return transition(self.order.pk,member.user,state,'Test evidence',**kwargs)
    def test_cross_tenant_denied(self):
        with self.assertRaises(PermissionDenied):
            self.step(self.outsider,'issued')
    def test_funding_gate_and_delivery(self):
        self.step(self.admin,'issued')
        self.step(self.customer,'accepted')
        with self.assertRaises(ValidationError):
            self.step(self.admin,'funded')
        record_payment(self.order.pk,self.admin.user,'BANK-1',50000)
        self.step(self.admin,'funded')
        self.step(self.admin,'allocated',partner_id=self.partner.pk)
        self.step(self.partner,'in_progress')
        self.step(self.partner,'qa')
        self.step(self.admin,'delivered')
        self.order.refresh_from_db()
        self.assertEqual(self.order.state,'delivered')
        self.assertEqual(self.order.events.count(),7)
    def test_wrong_customer_denied(self):
        self.step(self.admin,'issued')
        other = self.member('wrong','customer')
        with self.assertRaises(PermissionDenied):
            self.step(other,'accepted')
    def test_overpayment_denied(self):
        self.step(self.admin,'issued')
        self.step(self.customer,'accepted')
        with self.assertRaises(ValidationError):
            record_payment(self.order.pk,self.admin.user,'BANK-2',100001)
