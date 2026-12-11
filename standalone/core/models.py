from django.conf import settings
from django.db import models

class Organization(models.Model):
    name = models.CharField(max_length=200)
    slug = models.SlugField(unique=True)

class Membership(models.Model):
    class Role(models.TextChoices):
        ADMIN = 'admin', 'Administrator'
        CUSTOMER = 'customer', 'Customer'
        PARTNER = 'partner', 'Delivery partner'
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    user = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    role = models.CharField(max_length=20, choices=Role.choices)
    active = models.BooleanField(default=True)
    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization','user'], name='unique_org_user')]

class Lead(models.Model):
    organization = models.ForeignKey(Organization,on_delete=models.PROTECT)
    name = models.CharField(max_length=200)
    email = models.EmailField()
    company = models.CharField(max_length=200,blank=True)
    status = models.CharField(max_length=20,choices=[(s,s) for s in ('new','qualified','proposal','won','lost')],default='new')
    source = models.CharField(max_length=100,blank=True)
    created_at = models.DateTimeField(auto_now_add=True)

class Service(models.Model):
    organization = models.ForeignKey(Organization,on_delete=models.PROTECT)
    name = models.CharField(max_length=200)
    description = models.TextField(blank=True)
    price_minor = models.PositiveBigIntegerField()
    currency = models.CharField(max_length=3,default='ZAR')
    active = models.BooleanField(default=True)
