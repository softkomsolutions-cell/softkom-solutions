from django import forms
from django.core.exceptions import ValidationError

from .models import Lead, Membership, PartnerProfile, RecurringService, Service, Tender, TenderItem

MAX_AMOUNT = 9_223_372_036_854_775_807


def money(label, minimum=0):
    return forms.IntegerField(label=label, min_value=minimum, max_value=MAX_AMOUNT)


class ScopedForm(forms.ModelForm):
    def __init__(self, *args, organization, **kwargs):
        self.organization = organization
        super().__init__(*args, **kwargs)
        for field, model, role in (
            ('customer', Membership, Membership.Role.CUSTOMER),
            ('membership', Membership, Membership.Role.PARTNER),
            ('responsible', Membership, Membership.Role.ADMIN),
            ('service', Service, None),
        ):
            if field in self.fields:
                queryset = model.objects.filter(organization=organization, active=True)
                if role:
                    queryset = queryset.filter(role=role).select_related('user')
                self.fields[field].queryset = queryset

    def save(self, commit=True):
        obj = super().save(commit=False)
        if hasattr(obj, 'organization_id'):
            obj.organization = self.organization
        if commit:
            obj.save()
        return obj


class LeadForm(ScopedForm):
    class Meta:
        model = Lead
        fields = ['name', 'email', 'company', 'status', 'source']


class ServiceForm(ScopedForm):
    price_minor = money('Price in minor units', 1)

    class Meta:
        model = Service
        fields = ['name', 'description', 'price_minor', 'currency', 'active']

    def clean_currency(self):
        currency = self.cleaned_data['currency'].strip().upper()
        if len(currency) != 3 or not currency.isascii() or not currency.isalpha():
            raise ValidationError('Enter a three-letter currency code.')
        return currency


class PartnerForm(ScopedForm):
    class Meta:
        model = PartnerProfile
        fields = ['name', 'email', 'skills', 'status', 'vetting_notes', 'membership']

    def clean_membership(self):
        membership = self.cleaned_data['membership']
        if membership and PartnerProfile.objects.filter(membership=membership).exclude(pk=self.instance.pk).exists():
            raise ValidationError('This membership is already linked to a partner profile.')
        return membership


class RecurringForm(ScopedForm):
    interval_days = forms.IntegerField(min_value=1, max_value=3660)
    cost_minor = money('Partner fee in minor units')

    class Meta:
        model = RecurringService
        fields = ['customer', 'service', 'scope', 'cost_minor', 'interval_days', 'next_due', 'active']
        widgets = {'next_due': forms.DateInput(attrs={'type': 'date'}, format='%Y-%m-%d')}

    def clean(self):
        data = super().clean()
        if data.get('service') and data.get('cost_minor') is not None and data['cost_minor'] >= data['service'].price_minor:
            self.add_error('cost_minor', 'The partner fee must be below the catalogue price.')
        return data


class TenderForm(ScopedForm):
    class Meta:
        model = Tender
        fields = ['title', 'deadline', 'requirements', 'status', 'progress']
        widgets = {'deadline': forms.DateTimeInput(attrs={'type': 'datetime-local'}, format='%Y-%m-%dT%H:%M')}


class TenderItemForm(ScopedForm):
    class Meta:
        model = TenderItem
        fields = ['kind', 'title', 'responsible', 'due_on', 'notes', 'completed']
        widgets = {'due_on': forms.DateInput(attrs={'type': 'date'}, format='%Y-%m-%d')}


class QuoteForm(forms.Form):
    customer = forms.ModelChoiceField(queryset=Membership.objects.none())
    service = forms.ModelChoiceField(queryset=Service.objects.none())
    scope = forms.CharField(max_length=10000, widget=forms.Textarea)
    deposit_minor = money('Deposit in minor units')
    cost_minor = money('Partner fee in minor units')

    def __init__(self, *args, organization, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields['customer'].queryset = Membership.objects.filter(
            organization=organization, active=True, role=Membership.Role.CUSTOMER,
        ).select_related('user')
        self.fields['service'].queryset = Service.objects.filter(organization=organization, active=True).order_by('name')

    def clean(self):
        data = super().clean()
        service = data.get('service')
        if service:
            if data.get('deposit_minor', 0) > service.price_minor:
                self.add_error('deposit_minor', 'The deposit cannot exceed the catalogue price.')
            if data.get('cost_minor', 0) >= service.price_minor:
                self.add_error('cost_minor', 'The partner fee must be below the catalogue price.')
        return data


class RevisionForm(forms.Form):
    scope = forms.CharField(max_length=10000, widget=forms.Textarea)
    price_minor = money('Price in minor units', 1)
    deposit_minor = money('Deposit in minor units')
    cost_minor = money('Partner fee in minor units')
    evidence = forms.CharField(label='Revision reason', max_length=10000)


class TransitionForm(forms.Form):
    evidence = forms.CharField(label='Confirmation or reason', max_length=10000)
    partner = forms.ModelChoiceField(queryset=Membership.objects.none(), required=False)

    def __init__(self, *args, organization, target, **kwargs):
        super().__init__(*args, **kwargs)
        if target == 'allocated':
            self.fields['partner'].queryset = Membership.objects.filter(
                organization=organization, role=Membership.Role.PARTNER, active=True,
            ).select_related('user')
            self.fields['partner'].required = True
        else:
            del self.fields['partner']


class PaymentForm(forms.Form):
    reference = forms.CharField(max_length=200)
    amount_minor = money('Verified amount in minor units', 1)


class RefundForm(PaymentForm):
    payment = forms.ModelChoiceField(queryset=None)

    def __init__(self, *args, order, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields['payment'].queryset = order.payments.order_by('-pk')
        self.fields['payment'].label_from_instance = lambda payment: payment.reference


class ReferenceForm(forms.Form):
    reference = forms.CharField(max_length=200)


class MilestoneForm(forms.Form):
    title = forms.CharField(max_length=200)
    due_on = forms.DateField(widget=forms.DateInput(attrs={'type': 'date'}))


class TaskForm(forms.Form):
    title = forms.CharField(max_length=200)


class UploadForm(forms.Form):
    file = forms.FileField()


class ReviewForm(forms.Form):
    decision = forms.ChoiceField(choices=[('approved', 'Approve'), ('changes', 'Request changes')])
    notes = forms.CharField(max_length=10000, widget=forms.Textarea)


class WorkspaceInvitationForm(forms.Form):
    role = forms.ChoiceField(choices=[
        (Membership.Role.CUSTOMER, Membership.Role.CUSTOMER.label),
        (Membership.Role.PARTNER, Membership.Role.PARTNER.label),
    ])
    first_name = forms.CharField(max_length=150)
    last_name = forms.CharField(max_length=150, required=False)
    email = forms.EmailField()

    def clean_email(self):
        return self.cleaned_data['email'].strip().lower()
