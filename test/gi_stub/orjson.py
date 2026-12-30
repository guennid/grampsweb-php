"""Minimaler orjson-Stub fuer headless Gramps-Import-Tests.

Wird von gramps.gen.lib.json_utils importiert, aber fuer den XML-Import
nicht aufgerufen. Stellt die haeufig genutzten API-Namen bereit.
"""
import json as _json

OPT_INDENT_2 = 1
OPT_NON_STR_KEYS = 2
OPT_SORT_KEYS = 4
OPT_OMIT_MICROSECONDS = 8
OPT_PASSTHROUGH_DEFAULTS = 16
OPT_SERIALIZE_BYTEARRAYS = 32


class Opt:
    INDENT_2 = OPT_INDENT_2
    NON_STR_KEYS = OPT_NON_STR_KEYS
    SORT_KEYS = OPT_SORT_KEYS
    OMIT_MICROSECONDS = OPT_OMIT_MICROSECONDS
    PASSTHROUGH_DEFAULTS = OPT_PASSTHROUGH_DEFAULTS


def dumps(obj, option=0, default=None):
    return _json.dumps(obj, default=default).encode("utf-8")


def loads(data, default=None):
    if isinstance(data, (bytes, bytearray)):
        data = data.decode("utf-8")
    return _json.loads(data, object_hook=default)