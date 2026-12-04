import ipaddress
import json
import os
import socket
import sys
import time
import unicodedata
from urllib.error import HTTPError, URLError
from urllib.parse import urljoin
from urllib.request import Request, urlopen


POLL_SECONDS = 3
NETWORK_TIMEOUT_SECONDS = 8
PRINTER_TIMEOUT_SECONDS = 5


def texto_impressora(value):
    normalized = unicodedata.normalize("NFKD", str(value or ""))
    ascii_text = normalized.encode("ascii", "ignore").decode("ascii")
    safe_text = "".join(
        " " if ord(character) < 32 or ord(character) == 127 else character
        for character in ascii_text
    )
    return " ".join(safe_text.split())


def montar_ticket(job):
    order = job["comanda"]
    printer_type = job["tipo"]
    title = texto_impressora(job["setor"]).upper()
    if printer_type == "cancelamento":
        title = "CANCELAMENTO - " + title

    details = [f"COMANDA #{int(order['id'])}"]
    if order.get("mesa_numero"):
        details.append(f"MESA {texto_impressora(order['mesa_numero'])}")
    if order.get("cliente_nome"):
        details.append(texto_impressora(order["cliente_nome"]))

    lines = [
        "\x1b@",
        "\x1ba\x01",
        "\x1bE\x01",
        title,
        "\x1bE\x00",
        *details,
        "-" * 32,
        "\x1ba\x00",
    ]
    for item in job["itens"]:
        lines.append(f"{int(item['quantidade'])}x {texto_impressora(item['nome'])}")
    lines.extend(["-" * 32, "", "", ""])
    return "\n".join(lines).encode("ascii", "replace")


def validar_destino(printer):
    address = ipaddress.ip_address(printer["endereco_ip"])
    if (not (address.is_private or address.is_link_local)
            or address.is_loopback or address.is_unspecified or address.is_multicast):
        raise ValueError("O endereço da impressora precisa pertencer à rede local.")
    port = int(printer["porta"])
    if port < 1 or port > 65535:
        raise ValueError("A porta TCP da impressora é inválida.")
    return str(address), port


def api_request(base_url, token, endpoint, payload=None):
    body = None if payload is None else json.dumps(payload).encode("utf-8")
    request = Request(
        urljoin(base_url.rstrip("/") + "/", endpoint.lstrip("/")),
        data=body,
        headers={
            "Authorization": f"Bearer {token}",
            "Accept": "application/json",
            **({"Content-Type": "application/json"} if body is not None else {}),
        },
        method="GET" if body is None else "POST",
    )
    with urlopen(request, timeout=NETWORK_TIMEOUT_SECONDS) as response:
        result = json.loads(response.read().decode("utf-8"))
    if not isinstance(result, dict):
        raise RuntimeError("A API de impressão retornou uma resposta inválida.")
    if not result.get("success"):
        raise RuntimeError(result.get("message", "A API de impressão retornou um erro."))
    return result


def imprimir_job(job):
    host, port = validar_destino(job["impressora"])
    data = montar_ticket(job)
    with socket.create_connection((host, port), timeout=PRINTER_TIMEOUT_SECONDS) as connection:
        connection.settimeout(PRINTER_TIMEOUT_SECONDS)
        connection.sendall(data)


def executar():
    base_url = os.environ.get("PRINT_AGENT_BASE_URL", "").strip()
    token = os.environ.get("PRINT_AGENT_TOKEN", "").strip()
    try:
        poll_seconds = max(1, int(os.environ.get("PRINT_AGENT_POLL_SECONDS", POLL_SECONDS)))
    except ValueError:
        raise RuntimeError("PRINT_AGENT_POLL_SECONDS precisa ser um número inteiro.")
    if not base_url.startswith("https://"):
        raise RuntimeError("PRINT_AGENT_BASE_URL deve usar HTTPS.")
    if len(token) != 64:
        raise RuntimeError("Configure o token de 64 caracteres gerado em Administração > Impressoras.")

    print("Ponte de impressão conectada. Pressione Ctrl+C para encerrar.", flush=True)
    endpoint = "api/impressora_agent.php?action=poll"
    while True:
        try:
            response = api_request(base_url, token, endpoint)
            job = response.get("job")
            if not job:
                time.sleep(poll_seconds)
                continue
            try:
                imprimir_job(job)
            except (OSError, ValueError, KeyError, TypeError, RuntimeError) as error:
                print(f"Falha no ticket #{job.get('id', '?')}: {error}", file=sys.stderr, flush=True)
                try:
                    api_request(
                        base_url,
                        token,
                        "api/impressora_agent.php?action=complete",
                        {"job_id": job["id"], "success": False, "error": str(error)[:500]},
                    )
                except (HTTPError, URLError, TimeoutError, RuntimeError, KeyError, TypeError) as report_error:
                    print(f"Não foi possível registrar a falha na fila: {report_error}", file=sys.stderr, flush=True)
                time.sleep(poll_seconds)
                continue
            try:
                api_request(
                    base_url,
                    token,
                    "api/impressora_agent.php?action=complete",
                    {"job_id": job["id"], "success": True},
                )
                print(
                    f"Ticket #{job['id']} enviado para {job['impressora']['nome']}.",
                    flush=True,
                )
            except (HTTPError, URLError, TimeoutError, RuntimeError) as error:
                print(
                    f"Ticket #{job.get('id', '?')} foi enviado, mas a confirmação não chegou: {error}",
                    file=sys.stderr,
                    flush=True,
                )
                time.sleep(poll_seconds)
        except HTTPError as error:
            if error.code == 401:
                raise RuntimeError("Token da ponte recusado. Gere um novo token em Administração > Impressoras.")
            print(f"Falha HTTP ao consultar a fila: {error.code}", file=sys.stderr, flush=True)
            time.sleep(poll_seconds)
        except (URLError, TimeoutError, json.JSONDecodeError, RuntimeError) as error:
            print(f"Falha ao consultar a fila de impressão: {error}", file=sys.stderr, flush=True)
            time.sleep(poll_seconds)


if __name__ == "__main__":
    try:
        executar()
    except KeyboardInterrupt:
        print("\nPonte de impressão encerrada.", flush=True)
    except RuntimeError as error:
        print(f"Configuração inválida: {error}", file=sys.stderr)
        sys.exit(1)
