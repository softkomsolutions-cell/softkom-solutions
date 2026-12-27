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

    def __str__(self):
        return self.user.get_full_name() or self.user.get_username()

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

    def __str__(self):
        return self.name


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
        RECONCILED = 'reconciled', 'Reconciled'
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


class PartnerProfile(models.Model):
    class Status(models.TextChoices):
        APPLIED = 'applied', 'Applied'
        REVIEW = 'review', 'Under review'
        APPROVED = 'approved', 'Approved'
        REJECTED = 'rejected', 'Rejected'

    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    membership = models.OneToOneField(Membership, on_delete=models.PROTECT, null=True, blank=True)
    name = models.CharField(max_length=200)
    email = models.EmailField()
    skills = models.TextField()
    status = models.CharField(max_length=20, choices=Status, default=Status.APPLIED)
    vetting_notes = models.TextField(blank=True)

    def __str__(self):
        return self.name


class QuoteVersion(models.Model):
    order = models.ForeignKey(Order, on_delete=models.PROTECT, related_name='versions')
    number = models.PositiveIntegerField()
    scope = models.TextField()
    price_minor = models.PositiveBigIntegerField()
    deposit_minor = models.PositiveBigIntegerField()
    cost_minor = models.PositiveBigIntegerField()
    currency = models.CharField(max_length=3)
    issued_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['order', 'number'], name='unique_quote_version')]


class Milestone(models.Model):
    order = models.ForeignKey(Order, on_delete=models.PROTECT, related_name='milestones')
    title = models.CharField(max_length=200)
    due_on = models.DateField()
    completed = models.BooleanField(default=False)

    def __str__(self):
        return self.title


class Task(models.Model):
    milestone = models.ForeignKey(Milestone, on_delete=models.PROTECT, related_name='tasks')
    title = models.CharField(max_length=200)
    completed = models.BooleanField(default=False)


class Tender(models.Model):
    class Status(models.TextChoices):
        PROSPECT = 'prospect', 'Opportunity'
        PREPARING = 'preparing', 'Preparing'
        SUBMITTED = 'submitted', 'Submitted'
        DECIDED = 'decided', 'Decision received'
        WITHDRAWN = 'withdrawn', 'Withdrawn'

    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    title = models.CharField(max_length=200)
    deadline = models.DateTimeField(null=True, blank=True)
    requirements = models.TextField(blank=True)
    status = models.CharField(max_length=20, choices=Status, default=Status.PROSPECT)
    progress = models.TextField(blank=True)

    def __str__(self):
        return self.title


class TenderItem(models.Model):
    class Kind(models.TextChoices):
        REQUIREMENT = 'requirement', 'Submission requirement'
        QUOTATION = 'quotation', 'Subcontractor quotation'

    tender = models.ForeignKey(Tender, on_delete=models.PROTECT, related_name='items')
    kind = models.CharField(max_length=20, choices=Kind)
    title = models.CharField(max_length=200)
    responsible = models.ForeignKey(Membership, on_delete=models.PROTECT, null=True, blank=True)
    due_on = models.DateField(null=True, blank=True)
    notes = models.TextField(blank=True)
    completed = models.BooleanField(default=False)


class Document(models.Model):
    class Review(models.TextChoices):
        PENDING = 'pending', 'Pending review'
        APPROVED = 'approved', 'Approved'
        CHANGES = 'changes', 'Changes requested'
        SUPERSEDED = 'superseded', 'Superseded'

    order = models.ForeignKey(Order, on_delete=models.PROTECT, null=True, blank=True, related_name='documents')
    tender = models.ForeignKey(Tender, on_delete=models.PROTECT, null=True, blank=True, related_name='documents')
    uploaded_by = models.ForeignKey(Membership, on_delete=models.PROTECT)
    name = models.CharField(max_length=200)
    blob = models.FileField(upload_to='documents/')
    deliverable = models.BooleanField(default=False)
    review = models.CharField(max_length=20, choices=Review, default=Review.PENDING)
    review_notes = models.TextField(blank=True)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.CheckConstraint(
            condition=(
                models.Q(order__isnull=False, tender__isnull=True)
                | models.Q(order__isnull=True, tender__isnull=False, deliverable=False)
            ),
            name='document_single_parent',
        )]


class Invoice(models.Model):
    order = models.OneToOneField(Order, on_delete=models.PROTECT, related_name='invoice')
    amount_minor = models.PositiveBigIntegerField()
    currency = models.CharField(max_length=3)
    vat_minor = models.PositiveBigIntegerField(default=0)
    issued_at = models.DateTimeField(auto_now_add=True)


class Refund(models.Model):
    payment = models.ForeignKey(Payment, on_delete=models.PROTECT, related_name='refunds')
    reference = models.CharField(max_length=200, unique=True)
    amount_minor = models.PositiveBigIntegerField()
    actor = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class Settlement(models.Model):
    order = models.OneToOneField(Order, on_delete=models.PROTECT, related_name='settlement')
    partner = models.ForeignKey(Membership, on_delete=models.PROTECT)
    amount_minor = models.PositiveBigIntegerField()
    reference = models.CharField(max_length=200, unique=True)
    paid_at = models.DateTimeField(auto_now_add=True)
    paid_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)


class RecurringService(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    customer = models.ForeignKey(Membership, on_delete=models.PROTECT)
    service = models.ForeignKey(Service, on_delete=models.PROTECT)
    scope = models.TextField()
    cost_minor = models.PositiveBigIntegerField()
    interval_days = models.PositiveSmallIntegerField()
    next_due = models.DateField()
    active = models.BooleanField(default=True)


class Renewal(models.Model):
    recurring = models.ForeignKey(RecurringService, on_delete=models.PROTECT)
    due_on = models.DateField()
    order = models.OneToOneField(Order, on_delete=models.PROTECT)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['recurring', 'due_on'], name='unique_service_renewal')]


class IntakeEvent(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    provider = models.CharField(max_length=20)
    external_id = models.CharField(max_length=200)
    lead = models.ForeignKey(Lead, on_delete=models.PROTECT)
    scheduled_at = models.DateTimeField(null=True, blank=True)
    kind = models.CharField(max_length=32, blank=True)
    remote_url = models.URLField(blank=True)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(
            fields=['organization', 'provider', 'external_id'], name='unique_intake_event',
        )]


class EmailNotice(models.Model):
    order_event = models.ForeignKey(OrderEvent, on_delete=models.PROTECT)
    recipient = models.EmailField()
    sent_at = models.DateTimeField(null=True, blank=True)
    attempts = models.PositiveIntegerField(default=0)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['order_event', 'recipient'], name='unique_order_notice')]


class ProjectSync(models.Model):
    event = models.OneToOneField(OrderEvent, on_delete=models.PROTECT)
    synced_at = models.DateTimeField(null=True, blank=True)
    attempts = models.PositiveIntegerField(default=0)


class PaymentClaim(models.Model):
    order = models.ForeignKey(Order, on_delete=models.PROTECT, related_name='payment_claims')
    reference = models.CharField(max_length=200)
    amount_minor = models.PositiveBigIntegerField()
    submitted_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['order', 'reference'], name='unique_order_claim')]


class Workstream(models.Model):
    """Owner-private portfolio entry; independent of contractual orders and tenders."""
    BUSINESS = [(s, s) for s in ('Softkom', 'PS&I', 'Tenders', 'New ventures', 'Cash flow')]
    PRIORITY = [(s, s) for s in ('Urgent', 'High', 'Medium', 'Low')]
    STATUS = [(s, s) for s in ('Open', 'In progress', 'Blocked', 'Waiting', 'Monitoring', 'Scheduled', 'Complete', 'Closed')]
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    portfolio_owner = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    external_id = models.CharField(max_length=32)
    business = models.CharField(max_length=24, choices=BUSINESS)
    title = models.CharField(max_length=250)
    priority = models.CharField(max_length=12, choices=PRIORITY)
    status = models.CharField(max_length=20, choices=STATUS)
    proposed_owner = models.CharField(max_length=250, blank=True)
    execution_route = models.CharField(max_length=250, blank=True)
    next_due = models.DateField(null=True, blank=True)
    date_basis = models.CharField(max_length=250, blank=True)
    evidence_level = models.CharField(max_length=250, blank=True)
    latest_position = models.TextField(blank=True)
    next_action = models.TextField(blank=True)
    blocker = models.TextField(blank=True)
    source_reference = models.TextField(blank=True)
    finance = models.JSONField(default=list, blank=True)
    diary = models.JSONField(default=list, blank=True)
    tender = models.ForeignKey(Tender, on_delete=models.SET_NULL, null=True, blank=True)
    lead = models.ForeignKey(Lead, on_delete=models.SET_NULL, null=True, blank=True)
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization', 'portfolio_owner', 'external_id'], name='unique_private_workstream')]
