// Nunca activar DEBUG: bibliotecas de torrents pueden registrar passkeys y hashes.
delete process.env.DEBUG
const [{ default: WebTorrent }, { crearMotor }] = await Promise.all([import('webtorrent'), import('./motor.js')])
let motor
try {
  const trackersPermitidos = (process.env.TFLIX_STREAM_TRACKERS ?? '').split(',').map(x => x.trim().toLowerCase()).filter(Boolean)
  if (trackersPermitidos.some(x => !/^(?=.{1,253}$)[a-z0-9-]+(?:\.[a-z0-9-]+)+$/.test(x))) throw Error('trackers inválidos')
  const maxSesiones = Number(process.env.TFLIX_STREAM_MAX_SESIONES) > 0 ? Number(process.env.TFLIX_STREAM_MAX_SESIONES) : Infinity   // sin límite salvo que se defina
  motor = crearMotor({ secreto: process.env.TFLIX_STREAM_SECRET, Cliente: WebTorrent, trackersPermitidos, maxSesiones })
  motor.servidor.on('error', () => { process.stderr.write('No se pudo iniciar el servidor de streaming.\n'); process.exitCode = 1 })
  motor.servidor.listen(43127, '127.0.0.1')
} catch {
  process.stderr.write('Configuración de streaming inválida.\n'); process.exitCode = 1
}
for (const senal of ['SIGINT', 'SIGTERM']) process.once(senal, async () => { if (motor) await motor.cerrar(); process.exit() })
