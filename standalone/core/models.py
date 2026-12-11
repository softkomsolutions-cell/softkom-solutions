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


class Order(models.Model):
    class State(models.TextChoices):
        DRAFT = 'draft','Draft'
        ISSUED = 'issued','Issued'
        ACCEPTED = 'accepted','Accepted'
        FUNDED = 'funded','Funded'
        ALLOCATED = 'allocated','Allocated'
        IN_PROGRESS = 'in_progress','In progress'
        QA = 'qa','Quality review'
        DELIVERED = 'delivered','Delivered'
        CLOSED = 'closed','Closed'
        CANCELLED = 'cancelled','Cancelled'
    organization = models.ForeignKey(Organization,on_delete=models.PROTECT)
    customer = models.ForeignKey(Membership,on_delete=models.PROTECT,related_name='customer_orders')
    partner = models.ForeignKey(Membership,on_delete=models.PROTECT,related_name='partner_orders',null=True,blank=True)
    scope = models.TextField()
    currency = models.CharField(max_length=3,default='ZAR')
    price_minor = models.PositiveBigIntegerField()
    deposit_minor = models.PositiveBigIntegerField()
    cost_minor = models.PositiveBigIntegerField()
    state = models.CharField(max_length=20,choices=State.choices,default=State.DRAFT)
    created_at = models.DateTimeField(auto_now_add=True)
    class Meta:
        constraints = [
            models.CheckConstraint(condition=models.Q(price_minor__gt=0),name='order_positive_price'),
            models.CheckConstraint(condition=models.Q(deposit_minor__lte=models.F('price_minor')),name='order_deposit_limit'),
        ]

class Payment(models.Model):
    order = models.ForeignKey(Order,on_delete=models.PROTECT,related_name='payments')
    reference = models.CharField(max_length=200,unique=True)
    amount_minor = models.PositiveBigIntegerField()
    verified_by = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    verified_at = models.DateTimeField(auto_now_add=True)
    class Meta:
        constraints = [models.CheckConstraint(condition=models.Q(amount_minor__gt=0),name='payment_positive')]

class OrderEvent(models.Model):
    order = models.ForeignKey(Order,on_delete=models.PROTECT,related_name='events')
    actor = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    previous_state = models.CharField(max_length=20)
    next_state = models.CharField(max_length=20)
    evidence = models.TextField()
    created_at = models.DateTimeField(auto_now_add=True)
