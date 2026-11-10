# TFlix
Es un buscador y reproductor de torrents  para usuarios neofitos en la informatica(user friendly)

## Comandos
- Comprobar todo (obligatorio antes de dar algo por terminado): `python3 scripts/comprobar.py`
- Arranque rápido local: `scripts/arrancar_tflix.sh arrancar` (estado/parar/reiniciar disponibles)

## Stack
laravel ultima disponible, framework: react native, react, react electron, paquetes: npm php y los que haga falta. Tests: A elecion para dev pero isntalar Sentry · lint: A eleccion · formato: No se que es.

## Mapa
- `design/`
- `docs/`
- `scripts/`

## Reglas
- Reutiliza antes de crear: busca si ya existe algo parecido.
- Cambios mínimos y dentro del alcance pedido; nada de refactors no pedidos.
- Las librerías cambian rápido: si tienes la herramienta Context7 activa, consúltala antes de usar una API; si no, no asumas la última versión.
- Interfaz: usa SOLO los tokens de `DESIGN.md` (`var(--…)`), nunca colores ni medidas literales; tras cambiar la UI, haz una `captura` y comprueba que respeta el diseño.
- Código: Castellano.
- Nivel de autonomía pedido: equilibrado.
- Nivel de tests: amplio; las funcionalidades nuevas llevan su test.

## Pide permiso antes de
- Añadir dependencias · cambiar el esquema de datos · borrar archivos · tocar CI/CD.

## Prohibido
- Secretos en el código (usa `.env`, documentado en `.env.example`).
- Desactivar o debilitar tests para que pasen.

## Más contexto (léelo solo si la tarea lo toca)
- `docs/specs/proyecto.md` — qué es el proyecto (la ficha de la entrevista).
- `docs/specs/mvp.md` — alcance del MVP y lista de tareas.
- `docs/decisiones/` — por qué está hecho así.
