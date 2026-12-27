from django.contrib import admin
from django.contrib.auth import views as auth_views
from core import portal, workstreams
from core.intake import receive_event
from core.workspace import workspace
from django.urls import path
from core.views import memberships, dashboard, health
from core.order_api import orders, order_transition, order_payment

from core.catalogue_api import catalogue, customers

urlpatterns = [
    path('', workspace, name='workspace'),
    path('accounts/login/', auth_views.LoginView.as_view(template_name='core/login.html', next_page='/'), name='login'),
    path('accounts/logout/', auth_views.LogoutView.as_view(next_page='/accounts/login/'), name='logout'),
    path('accounts/password-reset/', auth_views.PasswordResetView.as_view(
        template_name='core/password_reset.html', email_template_name='core/password_reset_email.txt',
        subject_template_name='core/password_reset_subject.txt',
    ), name='password_reset'),
    path('accounts/password-reset/sent/', auth_views.PasswordResetDoneView.as_view(
        template_name='core/password_reset_done.html',
    ), name='password_reset_done'),
    path('accounts/reset/<uidb64>/<token>/', auth_views.PasswordResetConfirmView.as_view(
        template_name='core/password_reset_confirm.html',
    ), name='password_reset_confirm'),
    path('accounts/reset/done/', auth_views.PasswordResetCompleteView.as_view(
        template_name='core/password_reset_complete.html',
    ), name='password_reset_complete'),
    path('work/<slug:slug>/workstreams/', workstreams.portfolio, name='workstreams'),
    path('work/<slug:slug>/workstreams/import/', workstreams.import_register, name='workstream-import'),
    path('work/<slug:slug>/workstreams/<int:pk>/', workstreams.detail, name='workstream-detail'),
    path('work/<slug:slug>/quote/', portal.quote, name='quote'),
    path('work/<slug:slug>/members/', portal.members, name='members'),
    path('work/<slug:slug>/report/', portal.report, name='report'),
    path('work/<slug:slug>/modules/<slug:section>/', portal.module, name='module'),
    path('work/<slug:slug>/modules/<slug:section>/<int:pk>/', portal.module, name='module-edit'),
    path('work/<slug:slug>/tenders/<int:pk>/<slug:action>/', portal.tender_action, name='tender-action'),
    path('work/<slug:slug>/tenders/<int:pk>/<slug:action>/<int:item_id>/', portal.tender_action, name='tender-item'),
    path('work/<slug:slug>/orders/<int:pk>/', portal.order_detail, name='order-detail'),
    path('work/<slug:slug>/orders/<int:pk>/invoice/', portal.invoice_detail, name='invoice'),
    path('work/<slug:slug>/orders/<int:pk>/actions/<slug:action>/', portal.order_action, name='order-action'),
    path('work/<slug:slug>/orders/<int:pk>/actions/<slug:action>/<str:target>/', portal.order_action, name='transition'),
    path('work/<slug:slug>/orders/<int:pk>/milestones/<int:milestone_id>/<slug:action>/', portal.task_action, name='task-action'),
    path('work/<slug:slug>/orders/<int:pk>/milestones/<int:milestone_id>/<slug:action>/<int:task_id>/', portal.task_action, name='task-done'),
    path('work/<slug:slug>/orders/<int:pk>/documents/<int:document_id>/', portal.order_document, name='order-document'),
    path('work/<slug:slug>/orders/<int:pk>/documents/<int:document_id>/<slug:mode>/', portal.order_document, name='document-review'),
    path('api/integrations/<slug:slug>/<slug:provider>/', receive_event),
    path('api/organizations/<slug:slug>/catalogue/', catalogue),
    path('api/organizations/<slug:slug>/customers/', customers),
    path('admin/', admin.site.urls),
    path('api/health/', health),
    path('api/memberships/', memberships),
    path('api/organizations/<slug:slug>/dashboard/', dashboard),
    path('api/organizations/<slug:slug>/orders/', orders),
    path('api/organizations/<slug:slug>/orders/<int:pk>/transition/', order_transition),
    path('api/organizations/<slug:slug>/orders/<int:pk>/payments/', order_payment),
]

