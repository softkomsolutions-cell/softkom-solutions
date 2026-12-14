from django.contrib.auth.decorators import login_required
from django.shortcuts import render

from .models import Membership
from .portal import MODULES, display_amount, visible_orders


@login_required
def workspace(request):
    memberships = Membership.objects.filter(user=request.user, active=True).select_related('organization')
    sections = []
    for member in memberships:
        orders = visible_orders(member).order_by('-pk')[:100]
        sections.append({
            'member': member,
            'orders': [{'record': order, 'price': display_amount(order.price_minor)} for order in orders],
            'modules': [(key, module[0]) for key, module in MODULES.items()] if member.role == 'admin' else [],
        })
    return render(request, 'core/workspace.html', {'sections': sections})
