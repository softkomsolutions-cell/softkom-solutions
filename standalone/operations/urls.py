from django.contrib import admin
from django.urls import path
from django.http import JsonResponse
from core.views import memberships, dashboard
from core.order_api import orders, order_transition, order_payment

urlpatterns = [
    path('admin/', admin.site.urls),
    path('api/health/', lambda request: JsonResponse({'status':'ok'})),
    path('api/memberships/', memberships),
    path('api/organizations/<slug:slug>/dashboard/', dashboard),
    path('api/organizations/<slug:slug>/orders/', orders),
    path('api/organizations/<slug:slug>/orders/<int:pk>/transition/', order_transition),
    path('api/organizations/<slug:slug>/orders/<int:pk>/payments/', order_payment),
]
