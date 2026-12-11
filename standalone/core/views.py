from rest_framework.decorators import api_view
from rest_framework.response import Response
from rest_framework.exceptions import PermissionDenied
from .models import Membership, Lead, Service

@api_view(['GET'])
def memberships(request):
    return Response(list(Membership.objects.filter(user=request.user,active=True).values('organization__slug','organization__name','role')))

def require_admin(request, slug):
    membership = Membership.objects.filter(user=request.user,active=True,organization__slug=slug,role=Membership.Role.ADMIN).first()
    if not membership:
        raise PermissionDenied()
    return membership.organization

@api_view(['GET'])
def dashboard(request, slug):
    org = require_admin(request, slug)
    leads = Lead.objects.filter(organization=org)
    return Response({'leads':leads.count(),'qualified':leads.filter(status='qualified').count(),'won':leads.filter(status='won').count(),'services':Service.objects.filter(organization=org,active=True).count()})
