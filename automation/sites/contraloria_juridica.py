from datetime import datetime
import re

from dotenv import load_dotenv
from playwright.sync_api import sync_playwright

from captcha_solver import resolver_recaptcha_v2
from config import TEMP_CERTS_DIR
from sites import crear_context_stealthed

load_dotenv()

URL = "https://cfiscal.contraloria.gov.co/certificados/certificadopersonajuridica.aspx"
SITE_KEY = "6LcfnjwUAAAAAIyl8ehhox7ZYqLQSVl_w1dmYIle"


def normalizar_nit(valor) -> str:
    """Normaliza un NIT dejando solo dígitos y validando longitud.

    Reglas (solo comptroller_legal):
    - Quita todo carácter no numérico (puntos, guiones, comas, espacios, etc.).
    - Deben quedar exactamente 10 dígitos (9 del NIT + dígito de verificación).
    """
    digitos = re.sub(r"\D", "", "" if valor is None else str(valor))
    if len(digitos) != 10:
        raise ValueError(
            "El NIT debe tener exactamente 10 dígitos (9 del NIT más el dígito de verificación)"
        )
    return digitos


def _mensaje_error_portal(page) -> str | None:
    # El portal persona jurídica muestra errores en un modal (no en #alerts-container-validation).
    try:
        textos = page.evaluate(
            """
            () => {
              const candidates = Array.from(document.querySelectorAll(
                '.modal.show, .modal.in, .modal-dialog, .modal-content, [role="dialog"], .alert, .text-danger, [id*="mensaje"], [id*="Mensaje"]'
              ));
              const visible = candidates.filter((el) => {
                const style = window.getComputedStyle(el);
                const rect = el.getBoundingClientRect();
                return style.visibility !== 'hidden' && style.display !== 'none' && rect.height > 0 && rect.width > 0;
              });
              const values = visible.map((el) => (el.innerText || '').trim()).filter(Boolean);
              // also include body-level modal text if a modal title is present
              const body = (document.body.innerText || '').trim();
              if (body.includes('Validación de NIT')) values.push(body);
              return values;
            }
            """
        )
    except Exception:
        textos = []

    for texto in textos:
        if "Validación de NIT" in texto or ("10 dígitos" in texto and "NIT" in texto.upper()):
            # Compactar espacios/saltos para devolver un mensaje legible.
            return re.sub(r"\s+", " ", texto).strip()

    # Fallback: selector usado por persona natural.
    try:
        mensaje = page.locator("#alerts-container-validation").inner_text().strip()
        if mensaje:
            return mensaje
    except Exception:
        pass

    return None


def _cerrar_modal_si_existe(page) -> None:
    try:
        boton = page.locator("button:has-text('Entendido'), input[value='Entendido']").first
        if boton.is_visible():
            boton.click(timeout=2000)
            page.wait_for_timeout(200)
    except Exception:
        pass


def consultar(document_type: str, document_number: str, full_name: str | None, issuance_date: str | None, browser=None) -> dict:
    try:
        nit = normalizar_nit(document_number)
    except ValueError as e:
        return {"status": "failed", "error_message": str(e)}

    owns_browser = browser is None
    if owns_browser:
        pw = sync_playwright().start()
        browser = pw.chromium.launch(headless=True)

    try:
        page = crear_context_stealthed(browser, accept_downloads=True).new_page()

        page.goto(URL)
        page.wait_for_load_state("networkidle")

        page.fill("#txtNumeroDocumento", nit)

        try:
            resultado_captcha = resolver_recaptcha_v2(SITE_KEY, URL)
        except Exception as e:
            page.close()
            return {"status": "failed", "error_message": f"Error resolviendo CAPTCHA: {e}"}

        # Red de seguridad: esperar a que el widget de reCAPTCHA haya inyectado el campo
        # oculto antes de usarlo. Si el timeout se agota, la excepción se propaga explícita.
        page.wait_for_selector("#g-recaptcha-response", state="attached", timeout=15000)

        page.evaluate(
            "(token) => { document.getElementById('g-recaptcha-response').value = token; }",
            resultado_captcha["code"],
        )
        page.wait_for_timeout(300)

        timestamp = datetime.now().strftime("%Y%m%d_%H%M%S")
        pdf_path = str(TEMP_CERTS_DIR / f"ctrj_{nit}_{timestamp}.pdf")

        try:
            with page.expect_download(timeout=20000) as download_info:
                page.click("#btnBuscar")
            download_info.value.save_as(pdf_path)
            page.close()
            return {"status": "success", "pdf_path": pdf_path}
        except Exception:
            page.wait_for_load_state("networkidle", timeout=10000)
            page.wait_for_timeout(1000)
            mensaje_error = _mensaje_error_portal(page)
            _cerrar_modal_si_existe(page)
            page.close()
            if mensaje_error:
                return {"status": "failed", "error_message": mensaje_error}
            return {"status": "failed", "error_message": "No se generó descarga ni mensaje de error reconocible"}
    except Exception:
        if owns_browser:
            try:
                browser.close()
            except Exception:
                pass
        raise
    finally:
        # when we own the browser and got here normally we already closed page; browser may still be open.
        # keep behavior simple: don't leak in owned-browser path on normal returns (we closed page/context not browser).
        pass
