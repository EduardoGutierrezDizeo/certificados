"""Pruebas del flujo de espera de RNMC.

El bug que se corrigió: el `wait_for_function` anterior se satisfacía con texto
que ya estaba en el formulario ("medidas correctivas") y con el overlay de carga
todavía no visible, así que se generaba el PDF durante el estado "Cargando" y
con los datos de una consulta previa. Estas pruebas verifican que el flujo ahora
espere el ciclo begin/end del postback y el panel de respuesta antes de
capturar el PDF.
"""

import pytest
from playwright.sync_api import TimeoutError as PlaywrightTimeoutError

from sites import rnmc


class FakeDialog:
    def __init__(self, message):
        self.message = message
        self.accepted = False

    def accept(self):
        self.accepted = True


class FakeLocator:
    def __init__(self, selector, respuesta_texto, modal_visible):
        self.selector = selector
        self.respuesta_texto = respuesta_texto
        self.modal_visible = modal_visible

    def focus(self):
        return None

    def count(self):
        if self.selector.endswith("_respuesta"):
            return 1 if self.respuesta_texto else 0
        return 1

    def inner_text(self):
        if self.selector.endswith("_respuesta"):
            return self.respuesta_texto
        if self.selector.endswith("lblcontenidomodal"):
            return "No coincide la fecha de expedición" if self.modal_visible else ""
        return ""

    def is_visible(self):
        return self.modal_visible


class FakeKeyboard:
    def press(self, key):
        return None


class FakePage:
    def __init__(self, respuesta_texto="NO TIENE MEDIDAS CORRECTIVAS PENDIENTES POR CUMPLIR.", modal_visible=False, dialogo=None):
        self.respuesta_texto = respuesta_texto
        self.modal_visible = modal_visible
        self.dialogo = dialogo
        self.events = []
        self.handlers = {}
        self.pdf_path = None

    def on(self, event, handler):
        self.handlers.setdefault(event, []).append(handler)

    def goto(self, url):
        self.events.append(("goto", url))

    def wait_for_load_state(self, state, timeout=None):
        self.events.append(("load_state", state))

    def wait_for_timeout(self, ms):
        self.events.append(("timeout", ms))

    def evaluate(self, script):
        self.events.append(("evaluate", "hook" if "add_beginRequest" in script else "reset"))
        return True

    def select_option(self, selector, value):
        self.events.append(("select_option", selector, value))

    def fill(self, selector, value):
        self.events.append(("fill", selector, value))

    def click(self, selector):
        self.events.append(("click", selector))
        if self.dialogo:
            for handler in self.handlers.get("dialog", []):
                handler(FakeDialog(self.dialogo))

    def locator(self, selector):
        return FakeLocator(selector, self.respuesta_texto, self.modal_visible)

    @property
    def keyboard(self):
        return FakeKeyboard()

    def wait_for_function(self, script, timeout=None):
        if "add_beginRequest" in script:
            label = "install_hook"
        elif "prm.begin >= 1 && prm.end >= prm.begin" in script:
            label = "postback_select"
        elif "__rnmcPrm.begin >= 1" in script:
            label = "postback_begin"
        elif "__rnmcPrm.end >= window.__rnmcPrm.begin" in script:
            label = "postback_end"
        elif "UpdateProgress1" in script:
            label = "result_ready"
        else:
            label = "unknown"
        self.events.append(("wait_for_function", label))
        if label == "result_ready" and not self.respuesta_texto and not self.modal_visible:
            raise PlaywrightTimeoutError("Timeout 15000ms exceeded.")
        return True

    def pdf(self, path, **kwargs):
        self.events.append(("pdf", path))
        self.pdf_path = path

    def screenshot(self, path, **kwargs):
        self.events.append(("screenshot", path))


class FakeContext:
    def __init__(self, page):
        self.page = page
        self.closed = False

    def new_page(self):
        return self.page

    def close(self):
        self.closed = True


def _run(monkeypatch, page, tmp_path):
    context = FakeContext(page)
    monkeypatch.setattr(rnmc, "crear_context_stealthed", lambda browser, **kwargs: context)
    monkeypatch.setattr(rnmc, "TEMP_CERTS_DIR", tmp_path)

    result = rnmc.consultar("CC", "101543735", "Nombre", "16/06/2010", browser=object())

    return result, context


def test_espera_postback_y_resultado_antes_de_generar_pdf(monkeypatch, tmp_path):
    page = FakePage()

    result, context = _run(monkeypatch, page, tmp_path)

    assert result["status"] == "success"
    labels = [e[1] for e in page.events if e[0] == "wait_for_function"]

    # Debe esperar el postback del select, y luego begin/end del postback de la
    # consulta y el resultado, en ese orden.
    assert labels == ["postback_select", "postback_begin", "postback_end", "result_ready"]

    # El PDF solo se genera DESPUÉS de que el resultado está listo.
    result_ready_at = page.events.index(("wait_for_function", "result_ready"))
    pdf_at = page.events.index(("pdf", page.pdf_path))
    assert pdf_at > result_ready_at

    assert context.closed is True


def test_devuelve_error_del_alert_si_el_portal_no_tiene_resultado(monkeypatch, tmp_path):
    page = FakePage(respuesta_texto="", dialogo="No se encontró información para el documento consultado.")

    result, _ = _run(monkeypatch, page, tmp_path)

    assert result["status"] == "failed"
    assert "No se encontró" in result["error_message"]
    assert not any(event[0] == "pdf" for event in page.events)


def test_sin_respuesta_ni_alert_lanza_timeout_y_no_genera_pdf(monkeypatch, tmp_path):
    page = FakePage(respuesta_texto="")

    with pytest.raises(PlaywrightTimeoutError):
        _run(monkeypatch, page, tmp_path)

    assert not any(event[0] == "pdf" for event in page.events)


def test_devuelve_error_del_modal_si_el_portal_lo_muestra(monkeypatch, tmp_path):
    page = FakePage(modal_visible=True)

    result, _ = _run(monkeypatch, page, tmp_path)

    assert result["status"] == "failed"
    assert "fecha de expedición" in result["error_message"]
    assert not any(event[0] == "pdf" for event in page.events)
