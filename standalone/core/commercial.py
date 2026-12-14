from datetime import timedelta

from django.core.exceptions import PermissionDenied, ValidationError
from django.db import transaction
from django.db.models import Max, Sum
from django.utils import timezone

from .models import Invoice, Membership, Order, OrderEvent, QuoteVersion, RecurringService, Refund, Renewal, Settlement


def total(records, field='amount_minor'):
    return records.aggregate(total=Sum(field))['total'] or 0


def net_received(order):
    return total(order.payments) - total(Refund.objects.filter(payment__order=order))


def admin_order(order_id, actor):
    order = Order.objects.select_for_update().get(pk=order_id)
    if not Membership.objects.filter(
        organization=order.organization, user=actor, active=True, role=Membership.Role.ADMIN,
    ).exists():
        raise PermissionDenied()
    return order


def snapshot_quote(order):
    QuoteVersion.objects.create(
        order=order, number=(order.versions.aggregate(latest=Max('number'))['latest'] or 0) + 1,
        scope=order.scope, currency=order.currency, price_minor=order.price_minor,
        deposit_minor=order.deposit_minor, cost_minor=order.cost_minor,
    )


@transaction.atomic
def revise_quote(order_id, actor, scope, price_minor, deposit_minor, cost_minor, evidence):
    order = admin_order(order_id, actor)
    if order.state not in (Order.State.DRAFT, Order.State.ISSUED, Order.State.ACCEPTED) or order.payments.exists():
        raise ValidationError('Only quotations without recorded payments can be revised.')
    if not scope.strip() or not evidence.strip() or not (0 <= cost_minor < price_minor and 0 <= deposit_minor <= price_minor):
        raise ValidationError('Scope, a reason, positive margin and a valid deposit are required.')
    previous_state = order.state
    if previous_state != Order.State.DRAFT and not order.versions.exists():
        snapshot_quote(order)
    order.scope = scope.strip()
    order.price_minor = price_minor
    order.deposit_minor = deposit_minor
    order.cost_minor = cost_minor
    order.state = Order.State.DRAFT
    order.save(update_fields=['scope', 'price_minor', 'deposit_minor', 'cost_minor', 'state'])
    OrderEvent.objects.create(
        order=order, actor=actor, previous_state=previous_state, next_state=order.state, evidence=evidence.strip(),
    )
    return order


@transaction.atomic
def record_refund(order_id, actor, payment_id, reference, amount_minor):
    order = admin_order(order_id, actor)
    if order.state not in (Order.State.ACCEPTED, Order.State.FUNDED, Order.State.CANCELLED):
        raise ValidationError('Refunds can be recorded before allocation or on cancelled orders.')
    payment = order.payments.filter(pk=payment_id).first()
    if not payment or not reference.strip() or not 0 < amount_minor <= payment.amount_minor - total(payment.refunds):
        raise ValidationError('Select a payment and enter an amount within its refundable balance.')
    refund = Refund.objects.create(payment=payment, reference=reference.strip(), amount_minor=amount_minor, actor=actor)
    if order.state == Order.State.FUNDED and net_received(order) < max(1, order.deposit_minor):
        order.state = Order.State.ACCEPTED
        order.save(update_fields=['state'])
        OrderEvent.objects.create(
            order=order, actor=actor, previous_state=Order.State.FUNDED,
            next_state=Order.State.ACCEPTED, evidence='Net funding fell below the required deposit.',
        )
    return refund


@transaction.atomic
def settle_order(order_id, actor, reference):
    order = admin_order(order_id, actor)
    if order.state != Order.State.RECONCILED or not order.partner_id:
        raise ValidationError('Reconciliation and an assigned partner are required.')
    if not reference.strip():
        raise ValidationError('Enter the verified settlement reference.')
    if Settlement.objects.filter(order=order).exists():
        raise ValidationError('This partner settlement has already been recorded.')
    return Settlement.objects.create(
        order=order, partner=order.partner, amount_minor=order.cost_minor, reference=reference.strip(), paid_by=actor,
    )


@transaction.atomic
def create_renewal(recurring_id):
    recurring = RecurringService.objects.select_for_update().select_related('customer', 'service').get(pk=recurring_id)
    if not recurring.active or recurring.next_due > timezone.localdate():
        return None
    if not recurring.customer.active or not recurring.service.active:
        raise ValidationError('An active customer and catalogue service are required.')
    if recurring.customer.organization_id != recurring.organization_id or recurring.service.organization_id != recurring.organization_id:
        raise ValidationError('The customer and catalogue service must belong to the same organization.')
    if recurring.customer.role != Membership.Role.CUSTOMER or recurring.cost_minor >= recurring.service.price_minor:
        raise ValidationError('A customer membership and positive margin are required.')
    order = Order.objects.create(
        organization=recurring.organization, customer=recurring.customer,
        scope=f'{recurring.service.name}: {recurring.scope}', currency=recurring.service.currency,
        price_minor=recurring.service.price_minor, deposit_minor=recurring.service.price_minor,
        cost_minor=recurring.cost_minor,
    )
    Renewal.objects.create(recurring=recurring, due_on=recurring.next_due, order=order)
    recurring.next_due += timedelta(days=recurring.interval_days)
    recurring.save(update_fields=['next_due'])
    return order
