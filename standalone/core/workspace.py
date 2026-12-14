from django.contrib.auth.decorators import login_required
from django.shortcuts import render
from .models import Membership, Order

@login_required
def workspace(request):
    memberships = Membership.objects.filter(user=request.user, active=True).select_related('organization')
    sections = []
    for member in memberships:
        orders = Order.objects.filter(organization=member.organization)
        if member.role == 'customer':
            orders = orders.filter(customer=member).exclude(state='draft')
        elif member.role == 'partner':
            orders = orders.filter(partner=member)
        elif member.role != 'admin':
            continue
        sections.append({'member': member, 'orders': orders.order_by('-pk')[:100]})
    return render(request, 'core/workspace.html', {'sections': sections})
