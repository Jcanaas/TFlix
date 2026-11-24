<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'estado'])]
#[Hidden(['password', 'remember_token', 'avatar', 'banner'])]
#[Appends(['avatar_url', 'banner_url'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** El superadmin se reconoce por correo (TFLIX_SUPERADMIN_EMAIL, varios separados por comas): no se puede quitar desde la app. */
    public function esSuperadmin(): bool
    {
        $correos = array_filter(array_map(fn (string $correo) => strtolower(trim($correo)), explode(',', (string) config('services.superadmin_email'))));

        return $this->email !== null && in_array(strtolower($this->email), $correos, true);
    }

    /** Administra quien tiene el rol «admin» y el superadmin. */
    public function esAdmin(): bool
    {
        return $this->rol === 'admin' || $this->esSuperadmin();
    }

    /** «superadmin», «admin» o «usuario». */
    public function rolEfectivo(): string
    {
        return $this->esSuperadmin() ? 'superadmin' : ($this->rol === 'admin' ? 'admin' : 'usuario');
    }

    /** El almacenamiento del motor lo ven y limpian los administradores. */
    public function puedeAdministrarAlmacenamiento(): bool
    {
        return $this->esAdmin();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * URL pública de una imagen de perfil guardada (o null). El nombre aleatorio del archivo cambia al subir otra, así que sirve de versión.
     */
    public static function urlImagen(?string $ruta): ?string
    {
        return $ruta ? '/comunidad/imagenes/'.basename($ruta) : null;
    }

    protected function avatarUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => self::urlImagen($this->avatar));
    }

    protected function bannerUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => self::urlImagen($this->banner));
    }
}
