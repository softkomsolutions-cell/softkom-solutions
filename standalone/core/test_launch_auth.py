"""Authentication launch checks with synthetic accounts and in-memory email only."""
from django.contrib.auth import get_user_model
from django.core import mail
from django.test import TestCase, override_settings
from django.urls import reverse
from urllib.parse import urlsplit

from .models import Membership, Organization


@override_settings(EMAIL_BACKEND='django.core.mail.backends.locmem.EmailBackend')
class LaunchAuthTests(TestCase):
    def setUp(self):
        self.org = Organization.objects.create(name='Synthetic launch QA', slug='launch-qa')
        self.fixture_password = 'Synthetic-QA-only!45'
        self.members = {}
        for role in ('admin', 'customer', 'partner'):
            account = get_user_model().objects.create_user(
                username=f'qa-{role}', email=f'qa-{role}@example.test',
                password=self.fixture_password,
            )
            self.members[role] = Membership.objects.create(
                organization=self.org, user=account, role=role
            )

    def test_actual_login_and_logout_for_each_role(self):
        for role, member in self.members.items():
            with self.subTest(role=role):
                self.assertRedirects(self.client.get('/'), reverse('login') + '?next=/')
                signed_in = self.client.post(reverse('login'), {
                    'username': member.user.username, 'password': self.fixture_password,
                }, follow=True)
                self.assertContains(signed_in, 'Your workspaces')
                self.assertContains(signed_in, member.get_role_display())
                self.assertContains(signed_in, self.org.name)
                if role == 'admin':
                    self.assertContains(signed_in, 'Workspace members')
                else:
                    self.assertNotContains(signed_in, 'Workspace members')
                    self.assertEqual(self.client.get(reverse('members', args=[self.org.slug])).status_code, 403)
                self.client.post(reverse('logout'))
                self.assertRedirects(self.client.get('/'), reverse('login') + '?next=/')

    def test_password_reset_email_and_one_time_link(self):
        member = self.members['customer']
        reset = self.client.post(reverse('password_reset'), {'email': member.user.email}, secure=True)
        self.assertRedirects(reset, reverse('password_reset_done'))
        self.assertEqual(len(mail.outbox), 1)
        self.assertEqual(mail.outbox[0].to, [member.user.email])
        url = next(line.strip() for line in mail.outbox[0].body.splitlines() if line.startswith('https://'))
        link = urlsplit(url).path
        confirm = self.client.get(link, secure=True, follow=True)
        self.assertContains(confirm, 'Set your password')
        final_path = confirm.redirect_chain[-1][0]
        new_password = 'Synthetic-Reset-only!82'
        done = self.client.post(final_path, {
            'new_password1': new_password, 'new_password2': new_password,
        }, secure=True, follow=True)
        self.assertEqual(done.status_code, 200)
        member.user.refresh_from_db()
        self.assertTrue(member.user.check_password(new_password))
        self.assertFalse(member.user.check_password(self.fixture_password))
        self.assertContains(self.client.get(link, secure=True, follow=True), 'Reset link expired or invalid')
        self.assertTrue(self.client.login(username=member.user.username, password=new_password))

    def test_wrong_password_and_inactive_membership(self):
        member = self.members['admin']
        response = self.client.post(reverse('login'), {
            'username': member.user.username, 'password': 'not-the-password',
        })
        self.assertEqual(response.status_code, 200)
        self.assertRedirects(self.client.get('/'), reverse('login') + '?next=/')
        member.active = False
        member.save(update_fields=['active'])
        self.assertTrue(self.client.login(username=member.user.username, password=self.fixture_password))
        self.assertContains(self.client.get('/'), 'No active workspace membership')
        self.assertIn(self.client.get(reverse('members', args=[self.org.slug])).status_code, (403, 404))

    def test_anonymous_protected_api_denied(self):
        self.assertIn(self.client.get(reverse('memberships')).status_code, (401, 403))
        self.assertRedirects(self.client.get('/'), reverse('login') + '?next=/')
