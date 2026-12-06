#!/usr/bin/env python3
"""Ejecuta las comprobaciones del proyecto desde cualquier directorio."""

from pathlib import Path
import subprocess
import sys

raiz = Path(__file__).resolve().parent.parent
backend = raiz / "backend"
comandos = [
    ([sys.executable, "-m", "unittest", "scripts.test_arrancar_tflix"], raiz),
    ([sys.executable, "-m", "unittest", "scripts.test_preparar_entorno_motor"], raiz),
    ([sys.executable, "-m", "unittest", "scripts.test_copia_seguridad"], raiz),
    ([sys.executable, "-m", "unittest", "scripts.test_desplegar"], raiz),
    ([sys.executable, "-m", "unittest", "scripts.test_inventario_ui"], raiz),
    ([sys.executable, "scripts/check_tokens.py"], raiz),
    ([sys.executable, "-m", "unittest", "test_stream_proxy"], raiz),
    (["npm", "test"], backend / "streaming"),
    (["php", "artisan", "test"], backend),
    (["vendor/bin/pint", "--test"], backend),
    (["npm", "run", "build"], backend),
]

docker = None
try:
    docker = subprocess.run(["docker", "info"], capture_output=True).returncode == 0
except OSError:
    docker = False
if docker:
    motor = subprocess.run(
        ["docker", "ps", "--format", "{{.Names}}"], capture_output=True, text=True
    ).stdout.splitlines()
    if "tflix-motor" in motor:
        print(
            "\n>>> Motor en marcha: se omite la comprobación de aislamiento (parar antes con scripts/arrancar_motor.sh parar)."
        )
    else:
        comandos.append((["sh", "scripts/comprobar_aislamiento.sh"], raiz))
else:
    print(
        "\n>>> Docker no disponible: se omite la comprobación de aislamiento del motor de streaming."
    )

for comando, directorio in comandos:
    print(f"\n>>> {' '.join(comando)}", flush=True)
    try:
        resultado = subprocess.run(comando, cwd=directorio, check=False)
    except OSError as error:
        print(f"No se pudo ejecutar la comprobación: {error}", file=sys.stderr)
        sys.exit(1)
    if resultado.returncode:
        sys.exit(resultado.returncode)
