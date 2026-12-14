"""WSGI integration service. Deploy behind HTTPS with a persistent database path."""
import os
import sqlite3
import json
from integration import initialize, ingest

def application(environ, start_response):
    def respond(status, payload):
        start_response(status, [('Content-Type','application/json'),('Cache-Control','no-store')])
        return [json.dumps(payload).encode()]
    path = environ.get('PATH_INFO')
    if path == '/health' and environ.get('REQUEST_METHOD') == 'GET':
        return respond('200 OK', {'status':'ok'})
    if path != '/api/integration/events' or environ.get('REQUEST_METHOD') != 'POST':
        return respond('404 Not Found', {'error':'not found'})
    secret = os.environ.get('PM_INTEGRATION_SECRET','')
    database = os.environ.get('PM_DATABASE_PATH')
    if len(secret) < 32 or not database:
        return respond('503 Service Unavailable', {'error':'not configured'})
    try:
        length = int(environ.get('CONTENT_LENGTH') or '0')
        if not 0 < length <= 65536:
            raise ValueError('invalid length')
        body = environ['wsgi.input'].read(length)
        if len(body) != length:
            raise ValueError('incomplete body')
        db = sqlite3.connect(database, timeout=10)
        try:
            initialize(db)
            result = ingest(db, body, environ.get('HTTP_X_PM_TIMESTAMP',''),
                            environ.get('HTTP_X_PM_SIGNATURE',''), secret)
        finally:
            db.close()
        return respond('200 OK', result)
    except PermissionError:
        return respond('401 Unauthorized', {'error':'invalid signature'})
    except (ValueError, KeyError, TypeError, AttributeError):
        return respond('400 Bad Request', {'error':'invalid event'})
    except sqlite3.Error:
        return respond('503 Service Unavailable', {'error':'database unavailable'})
