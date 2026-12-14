from django.contrib import admin
from django.contrib.auth import views as auth_views
from core.workspace import workspace
from django.urls import path
from django.http import JsonResponse
from core.views import memberships, dashboard
from core.order_api import orders, order_transition, order_payment

from core.catalogue_api import catalogue, customers

urlpatterns = [
    path('', workspace, name='workspace'),
    path('accounts/login/', auth_views.LoginView.as_view(template_name='core/login.html', next_page='/'), name='login'),
    path('accounts/logout/', auth_views.LogoutView.as_view(next_page='/accounts/login/'), name='logout'),
    path('api/organizations/<slug:slug>/catalogue/', catalogue),
    path('api/organizations/<slug:slug>/customers/', customers),
    path('admin/', admin.site.urls),
    path('api/health/', lambda request: JsonResponse({'status':'ok'})),
    path('api/memberships/', memberships),
    path('api/organizations/<slug:slug>/dashboard/', dashboard),
    path('api/organizations/<slug:slug>/orders/', orders),
    path('api/organizations/<slug:slug>/orders/<int:pk>/transition/', order_transition),
    path('api/organizations/<slug:slug>/orders/<int:pk>/payments/', order_payment),
]
