"""Run a management command with the same private configuration as Passenger."""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))
import passenger_wsgi
from django.core.management import execute_from_command_line

execute_from_command_line(sys.argv)
