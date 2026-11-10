import { openSync, closeSync, read, write, unlink } from 'node:fs'
import { join } from 'node:path'

// Un único archivo opaco: jamás se usan nombres o rutas del torrent en disco.
export function crearAlmacen (directorio) {
  return class Almacen {
    constructor (tamano, opts) {
      this.tamano = tamano; this.longitud = opts.length; this.ruta = join(directorio, 'piezas')
      this.fd = openSync(this.ruta, 'wx+', 0o600); this.presentes = new Set(); this.cerrado = false
    }
    put (indice, datos, cb) {
      const inicio = indice * this.tamano
      if (this.cerrado || !Number.isSafeInteger(indice) || indice < 0 || datos.length !== Math.min(this.tamano, this.longitud - inicio)) return queueMicrotask(() => cb(Error('pieza')))
      write(this.fd, datos, 0, datos.length, inicio, (err, escritos) => {
        if (!err && escritos !== datos.length) err = Error('escritura incompleta')
        if (!err) this.presentes.add(indice)
        cb(err)
      })
    }
    get (indice, opciones, cb) {
      if (typeof opciones === 'function') { cb = opciones; opciones = {} }
      opciones ||= {}
      const offset = opciones.offset ?? 0
      const longitud = opciones.length ?? (Math.min(this.tamano, this.longitud - indice * this.tamano) - offset)
      if (this.cerrado || !this.presentes.has(indice) || offset < 0 || longitud < 0 || offset + longitud > Math.min(this.tamano, this.longitud - indice * this.tamano)) return queueMicrotask(() => cb(Error('pieza ausente')))
      const datos = Buffer.alloc(longitud)
      read(this.fd, datos, 0, longitud, indice * this.tamano + offset, (err, leidos) => cb(err || (leidos !== longitud ? Error('lectura incompleta') : null), datos))
    }
    close (cb = () => {}) { if (!this.cerrado) { this.cerrado = true; closeSync(this.fd) } queueMicrotask(cb) }
    destroy (cb = () => {}) { this.close(() => unlink(this.ruta, err => cb(err?.code === 'ENOENT' ? null : err))) }
  }
}
