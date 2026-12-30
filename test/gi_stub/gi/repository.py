"""Stub von gi.repository mit einem minimalen GLib, damit gramps.gen.headless
importiert werden kann (nur fuer lokale Import-Reproduktion, keine UI)."""
import os

_TMP = os.path.join(os.path.expanduser("~"), ".gramps_headless_stub")


class _UserDirectory:
    DIRECTORY_PICTURES = 0
    DIRECTORY_DOCUMENTS = 1
    DIRECTORY_DOWNLOAD = 2
    DIRECTORY_MUSIC = 3
    DIRECTORY_PUBLIC_SHARE = 4
    DIRECTORY_TEMPLATES = 5
    DIRECTORY_DESKTOP = 6


class GLib:
    UserDirectory = _UserDirectory

    @staticmethod
    def get_user_data_dir():
        return os.path.join(_TMP, "data")

    @staticmethod
    def get_user_config_dir():
        return os.path.join(_TMP, "config")

    @staticmethod
    def get_user_cache_dir():
        return os.path.join(_TMP, "cache")

    @staticmethod
    def get_user_special_dir(_dir):
        return _TMP

    @staticmethod
    def get_user_config_dir():
        return os.path.join(_TMP, "config")

    @staticmethod
    def filename_from_uri(uri):
        return uri

    @staticmethod
    def mkdir_with_parents(path, _mode):
        os.makedirs(path, exist_ok=True)
        return True


# Leere Stubs fuer den Fall, dass doch nach Gtk/Gdk gefragt wird.
class _Missing:
    def __init__(self, name):
        self._name = name

    def __getattr__(self, item):
        return _Missing(self._name + "." + item)

    def __call__(self, *a, **k):
        return _Missing(self._name + "()")


Gtk = _Missing("Gtk")
Gdk = _Missing("Gdk")
GObject = _Missing("GObject")
Pango = _Missing("Pango")


def require_version(*args, **kwargs):
    return None