import subprocess
from pathlib import Path
from tempfile import NamedTemporaryFile
from uuid import uuid4

from django.conf import settings
from django.core.exceptions import ValidationError
from django.db import transaction
from django.http import FileResponse, Http404

from .models import Document

MAX_BYTES = 10 * 1024 * 1024
SIGNATURES = {'.pdf': b'%PDF-', '.png': b'\x89PNG\r\n\x1a\n', '.jpg': b'\xff\xd8\xff', '.jpeg': b'\xff\xd8\xff'}
OFFICE_EXTENSIONS = {'.docx', '.xlsx', '.pptx'}


def save_document(file, member, *, order=None, tender=None):
    suffix = Path(file.name).suffix.lower()
    allowed = SIGNATURES.get(suffix) or (b'PK\x03\x04' if suffix in OFFICE_EXTENSIONS else None)
    header = file.read(8)
    file.seek(0)
    if file.size > MAX_BYTES or not allowed or not header.startswith(allowed):
        raise ValidationError('Upload a PDF, PNG, JPEG or modern Office document up to 10 MB.')
    if not settings.DOCUMENT_SCANNER:
        raise ValidationError('Document scanning is unavailable. Try again after the administrator restores it.')
    with NamedTemporaryFile(suffix=suffix) as temporary:
        for chunk in file.chunks():
            temporary.write(chunk)
        temporary.flush()
        try:
            result = subprocess.run(
                [settings.DOCUMENT_SCANNER, temporary.name], capture_output=True, timeout=30, check=False,
            )
        except (OSError, subprocess.TimeoutExpired) as exc:
            raise ValidationError('The file scanner is unavailable.') from exc
    if result.returncode != 0:
        raise ValidationError('The document did not pass the file scan.')
    file.seek(0)
    document = Document(
        order=order, tender=tender, uploaded_by=member, name=Path(file.name).name[:200],
        deliverable=order is not None and member.role == 'partner',
    )
    with transaction.atomic():
        document.blob.save(f'{uuid4().hex}{suffix}', file, save=False)
        try:
            document.save()
        except Exception:
            document.blob.delete(save=False)
            raise
    return document


def download(document):
    try:
        response = FileResponse(
            document.blob.open('rb'), as_attachment=True, filename=document.name,
            content_type='application/octet-stream',
        )
    except FileNotFoundError as exc:
        raise Http404 from exc
    response['Cache-Control'] = 'private, no-store'
    return response
