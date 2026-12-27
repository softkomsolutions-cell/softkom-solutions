import json
from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import TestCase
from django.urls import reverse
from .models import Organization, Membership, Workstream, Tender, Lead

class WorkstreamTests(TestCase):
    def setUp(self):
        self.org = Organization.objects.create(name='Example', slug='example')
        self.user = get_user_model().objects.create_user('owner', password='test-only')
        self.other = get_user_model().objects.create_user('other-admin', password='test-only')
        self.partner = get_user_model().objects.create_user('partner', password='test-only')
        for user, role in [(self.user,'admin'),(self.other,'admin'),(self.partner,'partner')]:
            Membership.objects.create(organization=self.org,user=user,role=role)
        self.tender = Tender.objects.create(organization=self.org,title='Example tender')
        self.lead = Lead.objects.create(organization=self.org,name='Example lead',email='example@example.invalid')
        self.client.force_login(self.user)
        self.url = reverse('workstream-import', args=['example'])

    def record(self):
        return {'external_id':'EX-01','business':'Tenders','title':'Example','priority':'Urgent',
                'status':'Waiting','proposed_owner':'Owner','execution_route':'Direct','next_due':'2027-01-01',
                'date_basis':'Checkpoint','evidence_level':'Partial','latest_position':'Unconfirmed',
                'next_action':'Check','blocker':'Approval','source_reference':'Example',
                'finance':[{'item':'Budget','amount_type':'Estimate','currency':'USD','low':'10','high':'20','qualification':'Not secured','source':'Example'}],
                'diary':[{'date':'2027-01-01','time':'09:00','event':'Check','status':'Tentative','qualification':'Unverified'}],
                'tender':{'pk':self.tender.pk,'contains':'Example tender'},
                'lead':{'pk':self.lead.pk,'contains':'Example lead'}}

    def upload(self, records, apply=False):
        file = SimpleUploadedFile('register.json',json.dumps({'schema':'softkom-workstreams-v1','workstreams':records}).encode())
        return self.client.post(self.url, {'dataset':file, **({'apply':'on'} if apply else {})})

    def test_preview_then_create_then_preserve(self):
        response = self.upload([self.record()])
        self.assertContains(response,'Create')
        self.assertEqual(Workstream.objects.count(),0)
        self.assertEqual(self.upload([self.record()], True).status_code,302)
        item = Workstream.objects.get()
        self.assertEqual(item.tender,self.tender)
        self.assertEqual(item.lead,self.lead)
        Workstream.objects.filter(pk=item.pk).update(status='Complete')
        self.assertEqual(self.upload([self.record()], True).status_code,302)
        item.refresh_from_db()
        self.assertEqual(item.status,'Complete')
        self.assertEqual(Workstream.objects.count(),1)
        self.assertEqual(Tender.objects.count(),1)
        self.assertEqual(Lead.objects.count(),1)

    def test_bad_link_and_duplicate_rejected(self):
        record=self.record()
        self.assertContains(self.upload([record,record], True),'duplicate workstream ID')
        record['tender']['contains']='not the matching tender'
        self.assertContains(self.upload([record],True),'could not be verified')
        self.assertEqual(Workstream.objects.count(),0)

    def test_owner_privacy_and_admin_requirement(self):
        self.upload([self.record()],True)
        item=Workstream.objects.get()
        detail=reverse('workstream-detail',args=['example',item.pk])
        portfolio=reverse('workstreams',args=['example'])
        self.assertContains(self.client.get(detail),'Example tender')
        self.assertContains(self.client.get(portfolio),'EX-01')
        self.client.force_login(self.other)
        self.assertEqual(self.client.get(detail).status_code,404)
        self.assertNotContains(self.client.get(portfolio),'EX-01')
        self.client.force_login(self.partner)
        self.assertEqual(self.client.get(portfolio).status_code,403)
        self.assertEqual(self.client.get(self.url).status_code,403)
