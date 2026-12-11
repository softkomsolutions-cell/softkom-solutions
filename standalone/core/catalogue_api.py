from rest_framework.decorators import api_view
from rest_framework.response import Response
from rest_framework.exceptions import PermissionDenied
from .models import Membership, Service

@api_view(['GET'])
def catalogue(request, slug):
    member = Membership.objects.filter(user=request.user, active=True, organization__slug=slug).first()
    if not member or member.role not in ('admin', 'customer'):
        raise PermissionDenied()
    return Response(list(Service.objects.filter(organization=member.organization, active=True).order_by('name').values('id','name','description','price_minor','currency')))

@api_view(['GET'])
def customers(request, slug):
    member = Membership.objects.filter(user=request.user, active=True, organization__slug=slug, role='admin').first()
    if not member:
        raise PermissionDenied()
    return Response(list(Membership.objects.filter(organization=member.organization, active=True, role='customer').order_by('user__username').values('id','user__username','user__first_name','user__last_name')))
