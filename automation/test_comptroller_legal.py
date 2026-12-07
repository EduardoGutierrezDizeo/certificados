import json
import threading
import time
from concurrent.futures import ThreadPoolExecutor

import pytest

import config
import worker
from sites import contraloria_juridica


def test_normalizar_nit_valid_cases():
    assert contraloria_juridica.normalizar_nit("8909039395") == "8909039395"
    assert contraloria_juridica.normalizar_nit("890.903.939-5") == "8909039395"
    assert contraloria_juridica.normalizar_nit("890 903 939 5") == "8909039395"
    assert contraloria_juridica.normalizar_nit("890,903,939-5") == "8909039395"
    assert contraloria_juridica.normalizar_nit("  890-903-939-5  ") == "8909039395"


@pytest.mark.parametrize("valor", ["123456789", "12345678901", "", None, "abc", "12.34.56-7"])
def test_normalizar_nit_invalid_cases(valor):
    with pytest.raises(ValueError) as exc:
        contraloria_juridica.normalizar_nit(valor)
    assert str(exc.value) == "El NIT debe tener exactamente 10 dígitos (9 del NIT más el dígito de verificación)"


def test_comptroller_legal_invalid_nit_fails_without_opening_browser(monkeypatch):
    opened = {"count": 0}

    class FakeBrowser:
        pass

    def fake_start():
        opened["count"] += 1
        raise AssertionError("No debe iniciar Playwright para NIT inválido")

    monkeypatch.setattr(contraloria_juridica, "sync_playwright", lambda: type("PW", (), {"start": staticmethod(fake_start)})())
    # also guard browser path
    result = contraloria_juridica.consultar("NIT", "123.456.789", None, None, browser=None)
    assert result["status"] == "failed"
    assert result["error_message"] == "El NIT debe tener exactamente 10 dígitos (9 del NIT más el dígito de verificación)"
    assert opened["count"] == 0


def test_comptroller_legal_routing_dry_run(monkeypatch):
    monkeypatch.setattr(worker.config, "DRY_RUN", True)
    monkeypatch.setattr(worker.config, "DRY_RUN_DURATION_SECONDS", 0.01)

    called = {"count": 0}

    def fake_handler(*args, **kwargs):
        called["count"] += 1
        return {"status": "success"}

    monkeypatch.setitem(worker.SITE_HANDLERS, "comptroller_legal", fake_handler)

    reported = []
    monkeypatch.setattr(worker, "reportar_resultado", lambda *a, **k: reported.append(a))

    payload = {
        "certificate_request_id": 99001,
        "site": "comptroller_legal",
        "document_type": "NIT",
        "document_number": "8909039395",
        "full_name": None,
        "issuance_date": None,
    }
    worker.procesar_job(payload)

    assert called["count"] == 0  # DRY_RUN no llama handler real
    assert reported == []        # DRY_RUN no reporta a Laravel


def test_comptroller_legal_has_independent_semaphore_limit(monkeypatch):
    assert "comptroller_legal" in config.SITE_CONCURRENCY
    assert config.SITE_CONCURRENCY["comptroller_legal"] == 2
    # independent key from comptroller
    assert "comptroller_legal" in worker.SITE_WAITING_COUNTERS
    assert "comptroller" in worker.SITE_WAITING_COUNTERS
    assert worker.SITE_WAITING_COUNTERS["comptroller_legal"] is not worker.SITE_WAITING_COUNTERS["comptroller"]


def test_comptroller_and_attorney_general_still_route_same(monkeypatch):
    monkeypatch.setattr(worker.config, "DRY_RUN", False)

    calls = []
    def handler(name):
        def _h(*args, **kwargs):
            calls.append((name, args))
            return {"status": "success", "pdf_path": "dummy.pdf"}
        return _h

    monkeypatch.setitem(worker.SITE_HANDLERS, "comptroller", handler("comptroller"))
    monkeypatch.setitem(worker.SITE_HANDLERS, "attorney_general", handler("attorney_general"))
    monkeypatch.setattr(worker, "reportar_resultado", lambda *a, **k: None)

    worker.procesar_job({
        "certificate_request_id": 1, "site": "comptroller", "document_type": "CC",
        "document_number": "123", "full_name": "A", "issuance_date": None,
    })
    worker.procesar_job({
        "certificate_request_id": 2, "site": "attorney_general", "document_type": "CC",
        "document_number": "456", "full_name": "B", "issuance_date": None,
    })

    assert [c[0] for c in calls] == ["comptroller", "attorney_general"]


def test_invalid_nit_not_requeued_by_worker(monkeypatch):
    """Un NIT inválido falla como resultado de datos (handler devuelve failed),
    el worker lo reporta como failed y NO lo reencola."""
    monkeypatch.setattr(worker.config, "DRY_RUN", False)
    # asegurar handler real (otros tests pueden haberlo reemplazado)
    monkeypatch.setitem(worker.SITE_HANDLERS, "comptroller_legal", contraloria_juridica.consultar)

    reports = []
    monkeypatch.setattr(worker, "reportar_resultado", lambda *a, **k: reports.append({"args": a, "kwargs": k}))
    requeues = []
    monkeypatch.setattr(worker, "reencolar_job", lambda payload: requeues.append(payload) or True)

    # use real handler (no browser should open for invalid NIT)
    payload = {
        "certificate_request_id": 99002,
        "site": "comptroller_legal",
        "document_type": "NIT",
        "document_number": "123",  # invalid
        "full_name": None,
        "issuance_date": None,
    }
    worker.procesar_job(payload)

    assert requeues == []
    assert len(reports) == 1
    assert reports[0]["args"][0] == 99002
    assert reports[0]["args"][1]["status"] == "failed"
    assert "10 dígitos" in reports[0]["args"][1]["error_message"]
