from django.core.exceptions import PermissionDenied, ValidationError
from django.db import transaction

from .commercial import net_received, snapshot_quote
from .models import Document, EmailNotice, Invoice, Membership, Order, OrderEvent, PartnerProfile, Payment, ProjectSync

EDGES = {
    ('draft', 'issued'): 'admin',
    ('issued', 'accepted'): 'customer',
    ('accepted', 'funded'): 'admin',
    ('funded', 'allocated'): 'admin',
    ('allocated', 'in_progress'): 'partner',
    ('in_progress', 'qa'): 'partner',
    ('qa', 'in_progress'): 'admin',
    ('qa', 'delivered'): 'admin',
    ('delivered', 'reconciled'): 'admin',
    ('reconciled', 'closed'): 'admin',
    ('draft', 'cancelled'): 'admin',
    ('issued', 'cancelled'): 'admin',
    ('accepted', 'cancelled'): 'admin',
    ('funded', 'cancelled'): 'admin',
}

NOTICE_ROLE = {
    'issued': 'customer', 'accepted': 'admin', 'funded': 'customer', 'allocated': 'partner',
    'qa': 'admin', 'delivered': 'customer', 'cancelled': 'customer',
}


@transaction.atomic
def transition(order_id, actor, target, evidence, partner_id=None):
    order = Order.objects.select_for_update().get(pk=order_id)
    member = Membership.objects.filter(organization=order.organization, user=actor, active=True).first()
    if not member or EDGES.get((order.state, target)) != member.role:
        raise PermissionDenied()
    if member.role == 'customer' and order.customer_id != member.pk:
        raise PermissionDenied()
    if member.role == 'partner' and order.partner_id != member.pk:
        raise PermissionDenied()
    if not evidence or not evidence.strip():
        raise ValidationError('Evidence is required.')
    if target == 'issued':
        if not Membership.objects.filter(pk=order.customer_id, organization=order.organization, role='customer', active=True).exists():
            raise ValidationError('Invalid customer.')
        if order.price_minor <= order.cost_minor or not order.scope.strip():
            raise ValidationError('Positive margin and scope required.')
        snapshot_quote(order)
    if target == 'accepted':
        Invoice.objects.update_or_create(order=order, defaults={'amount_minor': order.price_minor, 'currency': order.currency})
    if target in ('funded', 'allocated') and net_received(order) < max(1, order.deposit_minor):
        raise ValidationError('Verified funding required.')
    if target == 'allocated':
        partner = Membership.objects.filter(pk=partner_id, organization=order.organization, role='partner', active=True).first()
        if not partner:
            raise ValidationError('Invalid partner.')
        profile = PartnerProfile.objects.filter(membership=partner).first()
        if profile and (profile.organization_id != order.organization_id or profile.status != PartnerProfile.Status.APPROVED):
            raise ValidationError('The partner must pass vetting before allocation.')
        order.partner = partner
    if target == 'qa' and order.milestones.filter(completed=False).exists():
        raise ValidationError('Complete the project milestones before submitting for QA.')
    if target == 'delivered':
        deliverables = order.documents.filter(deliverable=True)
        if deliverables.exclude(review__in=[Document.Review.APPROVED, Document.Review.SUPERSEDED]).exists():
            raise ValidationError('Approve the submitted deliverables before delivery.')
    if target == 'reconciled' and (not Invoice.objects.filter(order=order).exists() or net_received(order) != order.price_minor):
        raise ValidationError('Reconciliation requires an invoice and full verified payment.')
    if target == 'closed' and order.cost_minor and not hasattr(order, 'settlement'):
        raise ValidationError('Record the partner settlement before closing.')
    if target == 'cancelled' and net_received(order):
        raise ValidationError('Record the refund of any verified funds before cancelling.')
    previous = order.state
    order.state = target
    order.save(update_fields=['state', 'partner'])
    event = OrderEvent.objects.create(
        order=order, actor=actor, previous_state=previous, next_state=target, evidence=evidence.strip(),
    )
    if target == 'accepted':
        ProjectSync.objects.create(event=event)
    recipient_role = NOTICE_ROLE.get(target)
    if recipient_role:
        recipients = Membership.objects.filter(
            organization=order.organization, active=True, role=recipient_role,
        ).exclude(user__email='')
        if recipient_role != 'admin':
            recipients = recipients.filter(pk=order.customer_id if recipient_role == 'customer' else order.partner_id)
        EmailNotice.objects.bulk_create([
            EmailNotice(order_event=event, recipient=email)
            for email in set(recipients.values_list('user__email', flat=True))
        ])
    return order


@transaction.atomic
def record_payment(order_id, actor, reference, amount_minor):
    order = Order.objects.select_for_update().get(pk=order_id)
    if not Membership.objects.filter(organization=order.organization, user=actor, active=True, role='admin').exists():
        raise PermissionDenied()
    reference = reference.strip()
    if type(amount_minor) is not int or amount_minor <= 0 or not reference:
        raise ValidationError('Invalid payment.')
    prior = Payment.objects.filter(reference=reference).first()
    if prior:
        if prior.order_id == order.pk and prior.amount_minor == amount_minor:
            return prior
        raise ValidationError('Payment reference is already recorded.')
    if order.state not in ('accepted', 'funded', 'allocated', 'in_progress', 'qa', 'delivered'):
        raise ValidationError('Order cannot receive payment.')
    if net_received(order) + amount_minor > order.price_minor:
        raise ValidationError('Payment exceeds outstanding balance.')
    return Payment.objects.create(order=order, reference=reference, amount_minor=amount_minor, verified_by=actor)
