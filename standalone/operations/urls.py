from django.contrib import admin
from django.urls import path
from django.http import JsonResponse
from core.views import memberships
urlpatterns = [path('admin/',admin.site.urls),path('api/health/',lambda request: JsonResponse({'status':'ok'})),path('api/memberships/',memberships)]
