<div align="center">

![TFlix](https://img.shields.io/badge/TFlix-proceso_IA_y_despliegue-20DF80?style=for-the-badge&labelColor=141514)
![Laravel](https://img.shields.io/badge/Laravel-13-1B1D1C?style=flat-square&labelColor=20DF80)
![Debian](https://img.shields.io/badge/Debian-12-1B1D1C?style=flat-square&labelColor=20DF80)
![HTTPS](https://img.shields.io/badge/HTTPS-Let's_Encrypt-1B1D1C?style=flat-square&labelColor=20DF80)

**Cómo se ha trabajado con la IA y cómo llega el código al servidor**

</div>

---

## 🧭 Resumen

TFlix se ha desarrollado en dos etapas con asistentes de IA y se publica en un servidor propio con un único comando. Este documento explica **qué se pidió a la IA**, **cómo se verificó cada cambio** y **cómo funciona la subida** a producción.

| Etapa | Herramienta | Qué hizo |
| :--- | :--- | :--- |
| 1 · Base del proyecto | **Jarvis** (agente del IDE) | Esqueleto Laravel, catálogo, motor de streaming, fuentes, reproducción. |
| 2 · Producto y despliegue | **Claude Code** | Backlog, comunidad, BSO, interfaz móvil, despliegue con HTTPS. |

---

## 🤖 Cómo se trabajó con la IA

### Principios que se impusieron

- 🔐 **Ningún secreto en el repositorio.** Las claves viven en `backend/.env` (no versionado) y solo viajan al servidor cifradas por SSH.
- ✅ **Nada se da por terminado sin pasar `python3 scripts/comprobar.py`.** Incluye PHPUnit, Node, Python, Pint, tokens de diseño y la compilación.
- 🧩 **Un commit por funcionalidad**, con mensaje claro y autoría de la cuenta del proyecto.
- 🎨 **Interfaz solo con tokens** (`var(--…)`): nunca colores ni medidas literales (`scripts/check_tokens.py`).
- 🙋 **Permiso antes de tocar lo sensible:** cambios de esquema, dependencias nuevas, CI/CD y borrados.

### Ciclo de trabajo típico

```mermaid
flowchart LR
    P[Petición] --> I[Investigar el código]
    I --> C[Cambio mínimo]
    C --> T[Pruebas y capturas]
    T --> K[comprobar.py]
    K --> M[Commit + PR]
    M --> D[Despliegue]
```

1. **Investigar** el código antes de cambiar nada.
2. **Cambio mínimo**, dentro del alcance pedido.
3. **Pruebas** nuevas para la lógica y **capturas** en 390 y 1440 px cuando cambia la interfaz.
4. **`comprobar.py`** en verde.
5. **Commit y PR**; la fusión a `main` se pide explícitamente.
6. **Despliegue** al servidor, también con permiso.

---

## 🚀 Cómo llega el código al servidor

El despliegue lo lanza una persona desde su equipo con un único comando. El script hace el resto por SSH.

```bash
CERTBOT_EMAIL=tu@correo TFLIX_SSH_CLAVE=~/.ssh/tflix_deploy \
  scripts/desplegar/desplegar.sh root@IP_DEL_SERVIDOR
```

### Fases

| # | Fase | Qué ocurre |
| :-: | :--- | :--- |
| 1 | 📤 **Subida** | `rsync` envía el código (sin `.env`, sin bases de datos, sin dependencias locales). |
| 2 | 🔑 **Claves** | Solo las claves necesarias viajan por el canal SSH cifrado y se escriben en `backend/.env`. |
| 3 | 🌐 **Comprobación DNS** | Verifica que el dominio apunta al servidor. |
| 4 | 📦 **Paquetes** | PHP 8.5 (o 8.4), Node, Composer (con firma verificada), Docker, nginx o Caddy. |
| 5 | 🗄️ **Copia previa** | Antes de migrar se guarda una copia de la base de datos. |
| 6 | ⚙️ **Compilación** | `composer install`, `npm run build`, migraciones y cachés. |
| 7 | 🎬 **Motor** | Reconstruye el contenedor del motor solo si cambió su código. |
| 8 | 🛡️ **Red** | Cortafuegos (`ufw`), fail2ban y copia diaria. |
| 9 | ✅ **Verificación** | Comprueba que `https://tflix.es` responde 200 antes de terminar. |

### Qué no se sube nunca

- `backend/.env` y `backend/streaming/.env.motor` (secretos).
- Bases de datos locales (`*.sqlite`) y copias de seguridad.
- `vendor/`, `node_modules/`, `.git/` y los datos de `storage/`.

### Errores típicos y su solución

| Síntoma | Causa | Solución |
| :--- | :--- | :--- |
| `Unable to locate package php8.5-opcache` | OPcache viene dentro de PHP 8.5 | El script ya lo detecta. |
| `Class "Laravel\Boost…" not found` al inicio | `config:clear` antes de instalar dependencias | Inofensivo; el despliegue continúa. |
| `Puerto 80 ocupado` | Otro servidor (Caddy) ya lo usa | TFlix se pone detrás de Caddy automáticamente. |
| Página sin estilos tras desplegar | Caché del navegador | Recarga forzada (Ctrl+F5). |

---

## 🔁 Qué se aprendió por el camino

- **El despliegue falló varias veces** (versión de PHP, `pipefail`, dependencias de Node en producción, convivencia con Caddy). Cada fallo quedó corregido y con test en `scripts/test_desplegar.py`.
- **La verificación visual importa.** Varias veces una captura reveló algo que los tests no veían: cabeceras que tapaban contenido, listas con un solo póster gigante, márgenes sin respirar.
- **No todo se puede arreglar desde el CSS.** Los tráilers de YouTube dibujan su propio título y controles dentro de un iframe; eso se documentó con sus límites, no se prometió lo imposible.
- **Lo que la IA no puede hacer:** no tiene acceso a tu correo ni a tus cuentas, no ve sonar un vídeo en tu navegador y no decide por ti qué fusionar o publicar.

---

<div align="center">

[⬅️ Volver al README](../README.md) · [📘 Guía del despliegue](DESPLIEGUE.md) · [🧪 Pruebas](06-proves.md)

</div>
