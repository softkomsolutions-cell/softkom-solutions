from django.core.exceptions import PermissionDenied as DjangoDenied, ValidationError
from django.db import IntegrityError
from rest_framework.decorators import api_view
from rest_framework.exceptions import PermissionDenied, NotFound, ValidationError as APIValidation
from rest_framework.response import Response
from rest_framework import serializers
from .models import Membership, Order
from .workflow import transition, record_payment

def scoped(request, slug):
    member = Membership.objects.filter(user=request.user, active=True, organization__slug=slug).first()
    if not member:
        raise PermissionDenied()
    orders = Order.objects.filter(organization=member.organization)
    if member.role == 'customer':
        orders = orders.filter(customer=member).exclude(state='draft')
    elif member.role == 'partner':
        orders = orders.filter(partner=member)
    elif member.role != 'admin':
        raise PermissionDenied()
    return member, orders

def representation(order, member):
    result = dict(id=order.pk, scope=order.scope, state=order.state, currency=order.currency)
    if member.role != 'partner':
        result.update(price_minor=order.price_minor, deposit_minor=order.deposit_minor)
    if member.role == 'admin':
        result['cost_minor'] = order.cost_minor
    return result

class TransitionInput(serializers.Serializer):
    target = serializers.ChoiceField(choices=Order.State.choices)
    evidence = serializers.CharField(max_length=10000)
    partner_id = serializers.IntegerField(min_value=1, required=False)

class PaymentInput(serializers.Serializer):
    reference = serializers.CharField(max_length=200)
    amount_minor = serializers.IntegerField(min_value=1)

@api_view(['GET'])
def orders(request, slug):
    member, queryset = scoped(request, slug)
    return Response([representation(o, member) for o in queryset.order_by('-pk')[:100]])

@api_view(['POST'])
def order_transition(request, slug, pk):
    member, queryset = scoped(request, slug)
    if not queryset.filter(pk=pk).exists():
        raise NotFound()
    data = TransitionInput(data=request.data)
    data.is_valid(raise_exception=True)
    try:
        order = transition(pk, request.user, **data.validated_data)
    except DjangoDenied:
        raise PermissionDenied()
    except ValidationError as exc:
        raise APIValidation(exc.messages)
    return Response(representation(order, member))

@api_view(['POST'])
def order_payment(request, slug, pk):
    member, queryset = scoped(request, slug)
    if member.role != 'admin':
        raise PermissionDenied()
    if not queryset.filter(pk=pk).exists():
        raise NotFound()
    data = PaymentInput(data=request.data)
    data.is_valid(raise_exception=True)
    try:
        payment = record_payment(pk, request.user, **data.validated_data)
    except DjangoDenied:
        raise PermissionDenied()
    except ValidationError as exc:
        raise APIValidation(exc.messages)
    except IntegrityError:
        raise APIValidation('Payment reference already recorded or invalid.')
    return Response({'id': payment.pk, 'reference': payment.reference}, status=201)
