from django.contrib import admin
from django.urls import path
from django.http import JsonResponse
from core.views import memberships, dashboard

urlpatterns = [
    path('admin/', admin.site.urls),
    path('api/health/', lambda request: JsonResponse({'status':'ok'})),
    path('api/memberships/', memberships),
    path('api/organizations/<slug:slug>/dashboard/', dashboard),
]
