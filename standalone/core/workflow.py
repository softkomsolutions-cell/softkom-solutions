from django.db import transaction
from django.db.models import Sum
from django.core.exceptions import PermissionDenied, ValidationError
from .models import Order, Membership, Payment, OrderEvent

@transaction.atomic
def transition(order_id, actor, target, evidence, partner_id=None):
    order = Order.objects.select_for_update().get(pk=order_id)
    member = Membership.objects.filter(organization=order.organization,user=actor,active=True).first()
    if not member:
        raise PermissionDenied()
    if not evidence or not evidence.strip():
        raise ValidationError('Evidence is required')
    edges = {
        ('draft','issued'):'admin',
        ('issued','accepted'):'customer',
        ('accepted','funded'):'admin',
        ('funded','allocated'):'admin',
        ('allocated','in_progress'):'partner',
        ('in_progress','qa'):'partner',
        ('qa','in_progress'):'admin',
        ('qa','delivered'):'admin',
        ('draft','cancelled'):'admin',
        ('issued','cancelled'):'admin',
    }
    if edges.get((order.state,target)) != member.role:
        raise PermissionDenied()
    if member.role == 'customer' and order.customer_id != member.pk:
        raise PermissionDenied()
    if member.role == 'partner' and order.partner_id != member.pk:
        raise PermissionDenied()
    if target == 'issued':
        if not Membership.objects.filter(pk=order.customer_id,organization=order.organization,role='customer',active=True).exists():
            raise ValidationError('Invalid customer')
        if order.price_minor <= order.cost_minor or not order.scope.strip():
            raise ValidationError('Positive margin and scope required')
    if target in ('funded','allocated'):
        received = order.payments.aggregate(total=Sum('amount_minor'))['total'] or 0
        if received < max(1,order.deposit_minor) or received > order.price_minor:
            raise ValidationError('Verified funding required')
    if target == 'allocated':
        partner = Membership.objects.filter(pk=partner_id,organization=order.organization,role='partner',active=True).first()
        if not partner:
            raise ValidationError('Invalid partner')
        order.partner = partner
    previous = order.state
    order.state = target
    order.save(update_fields=['state','partner'])
    OrderEvent.objects.create(order=order,actor=actor,previous_state=previous,next_state=target,evidence=evidence.strip())
    return order

@transaction.atomic
def record_payment(order_id, actor, reference, amount_minor):
    order = Order.objects.select_for_update().get(pk=order_id)
    if not Membership.objects.filter(organization=order.organization,user=actor,active=True,role='admin').exists():
        raise PermissionDenied()
    if order.state not in ('accepted','funded','allocated','in_progress','qa','delivered'):
        raise ValidationError('Order cannot receive payment')
    if type(amount_minor) is not int or amount_minor <= 0 or not reference.strip():
        raise ValidationError('Invalid payment')
    received = order.payments.aggregate(total=Sum('amount_minor'))['total'] or 0
    if received + amount_minor > order.price_minor:
        raise ValidationError('Payment exceeds outstanding balance')
    return Payment.objects.create(order=order,reference=reference.strip(),amount_minor=amount_minor,verified_by=actor)
