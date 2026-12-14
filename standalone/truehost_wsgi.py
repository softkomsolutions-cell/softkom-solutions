import json
import os
from pathlib import Path

private_settings = Path(__file__).resolve().parent.parent / 'private' / 'operations.json'
if private_settings.is_file():
    for name, value in json.loads(private_settings.read_text(encoding='utf-8')).items():
        os.environ.setdefault(name, value)

from operations.wsgi import application
