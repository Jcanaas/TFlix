import net from 'node:net'
import os from 'node:os'

const direcciones = Object.entries(os.networkInterfaces()).flatMap(([nombre, lista]) => (nombre === 'lo' || !lista) ? [] : lista)
const propia = direcciones.find(d => (d.family === 'IPv4' || d.family === 4) && !d.internal)?.address
if (!propia) {
  process.stderr.write('La pasarela no encontró la dirección de red.\n')
  process.exit(1)
}
const servidor = net.createServer(entrada => {
  const salida = net.connect(43127, '127.0.0.1')
  entrada.on('error', () => salida.destroy())
  salida.on('error', () => entrada.destroy())
  entrada.pipe(salida)
  salida.pipe(entrada)
})
servidor.on('error', () => {
  process.stderr.write('No se pudo iniciar la pasarela.\n')
  process.exit(1)
})
servidor.listen(43127, propia)
