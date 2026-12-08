import os
from datetime import datetime

from playwright.sync_api import TimeoutError as PlaywrightTimeoutError

from config import TEMP_CERTS_DIR
from sites import crear_context_stealthed

URL = "https://srvcnpc.policia.gov.co/PSC/frm_cnp_consulta.aspx"

TIPO_DOC_MAP = {"CC": "55", "CE": "57", "PA": "58", "NIT": "1"}

# El portal es ASP.NET AJAX: al consultar dispara un postback parcial y muestra
# el overlay #...UpdateProgress1 ("Cargando"). Anclarse al DOM/texto para saber
# cuándo terminó es frágil porque el formulario ya contiene frases como "medidas
# correctivas" ANTES de que arranque la petición, y el overlay aparece unos
# cientos de ms después del click. Eso hacía que el `wait_for_function` anterior
# devolviera de inmediato y se capturara el PDF con la pantalla de "Cargando".
#
# Solución: engancharse al PageRequestManager (beginRequest/endRequest) para
# esperar de forma determinista a que el postback REALMENTE empiece y termine.
_INSTALAR_HOOK_POSTBACK = """() => {
    window.__rnmcPrm = {begin: 0, end: 0};
    if (window.Sys && Sys.WebForms && Sys.WebForms.PageRequestManager) {
        const prm = Sys.WebForms.PageRequestManager.getInstance();
        prm.add_beginRequest(() => { window.__rnmcPrm.begin += 1; });
        prm.add_endRequest(() => { window.__rnmcPrm.end += 1; });
    }
    return true;
}"""

_REINICIAR_CONTADORES = "() => { window.__rnmcPrm = {begin: 0, end: 0}; }"

# Comienza y termina al menos un postback (begin >= 1 y end >= begin).
_ESPERAR_POSTBACK = """() => {
    const prm = window.__rnmcPrm;
    return !!prm && prm.begin >= 1 && prm.end >= prm.begin;
}"""

# El resultado solo está listo cuando el overlay de carga se ocultó Y el panel
# de respuesta tiene contenido (o hay un modal de error visible). El contenedor
# #...respuesta solo se renderiza cuando el portal respondió la consulta.
_ESPERAR_RESULTADO = """() => {
    const progress = document.getElementById('ctl00_ContentPlaceHolder3_UpdateProgress1');
    if (progress && getComputedStyle(progress).display !== 'none') {
        return false;
    }

    const respuesta = document.getElementById('ctl00_ContentPlaceHolder3_respuesta');
    if (respuesta && (respuesta.innerText || '').trim()) {
        return true;
    }

    const modal = document.getElementById('modalNotificaciones');
    const modalTexto = document.getElementById('ctl00_ContentPlaceHolder3_lblcontenidomodal');
    if (modal && getComputedStyle(modal).display !== 'none'
            && modalTexto && (modalTexto.innerText || '').trim()) {
        return true;
    }

    return false;
}"""


def consultar(document_type: str, document_number: str, full_name: str | None, issuance_date: str | None, browser=None) -> dict:
    if document_type not in TIPO_DOC_MAP:
        return {"status": "failed", "error_message": f"RNMC no soporta tipo de documento '{document_type}'"}

    if document_type == "CC" and not issuance_date:
        return {"status": "failed", "error_message": "RNMC requiere fecha de expedición para Cédula de Ciudadanía"}

    context = crear_context_stealthed(browser)
    page = context.new_page()
    dialogos: list[str] = []

    try:
        def manejar_dialogo(dialogo):
            dialogos.append(dialogo.message)
            dialogo.accept()

        page.on("dialog", manejar_dialogo)

        page.goto(URL)
        page.wait_for_load_state("networkidle")
        page.wait_for_timeout(1000)

        # Instalar el hook ANTES de tocar el formulario: seleccionar el tipo de
        # documento también dispara un postback y hay que esperarlo.
        page.evaluate(_INSTALAR_HOOK_POSTBACK)

        try:
            page.select_option("#ctl00_ContentPlaceHolder3_ddlTipoDoc", TIPO_DOC_MAP[document_type])
        except Exception as e:
            options = page.eval_on_selector(
                "#ctl00_ContentPlaceHolder3_ddlTipoDoc",
                "el => Array.from(el.options).map(o => ({value: o.value, text: o.text}))",
            )
            screenshot_path = os.path.join(str(TEMP_CERTS_DIR), f"rnmc_debug_{document_number}.png")
            page.screenshot(path=screenshot_path, full_page=True)
            return {"status": "failed", "error_message": f"select_option failed: {e} | options={options} | screenshot={screenshot_path}"}

        # Esperar a que termine el postback del cambio de tipo de documento.
        page.wait_for_function(_ESPERAR_POSTBACK, timeout=20000)
        page.wait_for_timeout(300)

        page.fill("#ctl00_ContentPlaceHolder3_txtExpediente", document_number)

        if document_type == "CC":
            page.fill("#txtFechaexp", issuance_date)
            page.keyboard.press("Escape")
            page.locator("#ctl00_ContentPlaceHolder3_txtExpediente").focus()
            page.wait_for_timeout(300)

        # Contadores en cero justo antes de consultar: a partir de aquí solo nos
        # interesa el postback que dispara la consulta.
        page.evaluate(_REINICIAR_CONTADORES)

        if document_type == "CC":
            page.click("#ctl00_ContentPlaceHolder3_btnConsultar2")
        else:
            page.click("#ctl00_ContentPlaceHolder3_btnConsultar")

        # Esperar el postback real: primero a que comience y luego a que termine.
        page.wait_for_function("() => window.__rnmcPrm && window.__rnmcPrm.begin >= 1", timeout=20000)
        page.wait_for_function("() => window.__rnmcPrm && window.__rnmcPrm.end >= window.__rnmcPrm.begin", timeout=60000)

        # Confirmar que el overlay se ocultó y el resultado ya está renderizado.
        # Si el portal en cambio respondió con un alert() (p. ej. "no se encontró"),
        # no habrá panel de respuesta: salimos con ese mensaje en vez de esperar
        # hasta el timeout y capturar una pantalla engañosa.
        try:
            page.wait_for_function(_ESPERAR_RESULTADO, timeout=15000)
        except PlaywrightTimeoutError:
            if dialogos:
                return {"status": "failed", "error_message": dialogos[-1]}
            raise

        page.wait_for_timeout(300)

        modal = page.locator("#modalNotificaciones")
        modal_texto = page.locator("#ctl00_ContentPlaceHolder3_lblcontenidomodal").inner_text().strip()
        if modal.is_visible() and modal_texto:
            return {"status": "failed", "error_message": modal_texto}

        respuesta = page.locator("#ctl00_ContentPlaceHolder3_respuesta")
        if respuesta.count() == 0 or not respuesta.inner_text().strip():
            if dialogos:
                return {"status": "failed", "error_message": dialogos[-1]}
            return {"status": "failed", "error_message": "No se detectó respuesta reconocible del sitio"}

        timestamp = datetime.now().strftime("%Y%m%d_%H%M%S")
        pdf_path = str(TEMP_CERTS_DIR / f"rnmc_{document_number}_{timestamp}.pdf")
        page.pdf(path=pdf_path, format="A4", print_background=True)

        return {"status": "success", "pdf_path": pdf_path}
    except Exception:
        screenshot_path = os.path.join(str(TEMP_CERTS_DIR), f"rnmc_error_{document_number}.png")
        try:
            page.screenshot(path=screenshot_path, full_page=True)
        except Exception:
            pass
        raise
    finally:
        context.close()
