<?php

// app/Models/Comercial.php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use App\Notifications\CustomResetPassword;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class Comercial extends Authenticatable
{
    use HasFactory, Notifiable, HasApiTokens, CanResetPassword;

    protected $table = 'comercial';
    protected $primaryKey = 'id';
    protected $keyType = 'string';
    public $timestamps = false;

    protected $fillable = [
        'id',
        'nombre',
        'id_sociedad',
        'usuario',
        'email',
        'responsable',
        'pagina_web',
        'contraseña',
        'dni',
        'sexo',
        'fecha_nacimiento',
        'fecha_alta',
        'referido',
        'direccion',
        'poblacion',
        'provincia',
        'cod_postal',
        'telefono',
        'fax',
        'path_licencia_cazador',
        'path_dni',
        'path_justificante_iban',
        'path_otros',
        'path_foto',
    ];

    // Solo afecta a la serialización JSON: `comercial/{id}` es público y devolvía el hash.
    protected $hidden = [
        'contraseña',
    ];

    public function sendPasswordResetNotification($token)
    {
        $this->notify(new CustomResetPassword($token));
    }

    public function sociedad()
    {
        return $this->belongsTo(Sociedad::class, 'id_sociedad', 'id');
    }

    public function comisiones()
    {
        return $this->hasMany(ComercialComision::class, 'id_comercial', 'id');
    }

    /**
     * Comercial «Web» de una sociedad: es el emisor de los seguros que contrata el socio por su cuenta
     * desde la web, para que no figuren como hechos por su comercial (petición de Canama, 28/12/2026).
     * Se crea la primera vez que hace falta. No puede entrar en la plataforma: contraseña aleatoria
     * que nadie conoce y sin email para recuperarla.
     */
    public static function webDeSociedad(int $sociedadId): self
    {
        $web = static::where('id_sociedad', $sociedadId)
            ->whereRaw("LOWER(LTRIM(RTRIM(nombre))) = 'web'")
            ->orderBy('id')
            ->first();

        if ($web) {
            return $web;
        }

        return static::create([
            'nombre' => 'Web',
            'id_sociedad' => $sociedadId,
            'usuario' => 'web_' . $sociedadId . '_' . Str::lower(Str::random(8)),
            'email' => '',
            'contraseña' => Hash::make(Str::random(48)),
            'dni' => '',
            'responsable' => 0,
            'pagina_web' => 1,
            'fecha_alta' => now()->toDateString(),
        ]);
    }

    public static function create(array $data)
    {
        $comercial = new static();

        $comercial->fill($data);
        $comercial->save();

        return $comercial;
    }



    public static function getComercialByProducto($letras_identificacion, $id)
    {
        $result = DB::table($letras_identificacion)
            ->select('comercial_id') // Especifica las columnas que quieres obtener
            ->where('id', $id) // Aplica el filtro por ID
            ->first(); // Obtén un único registro

        return $result ? $result->comercial_id : null; // Devuelve el valor de comercial_id o null si no hay resultados
    }

    // Funcion para ver si es responsable o no
    public static function isResponsable($id_comercial)
    {
        $comercial = Comercial::find($id_comercial);
        return $comercial->responsable;
    }

    /**
     * Get the password for the user.
     *
     * @return string
     */
    public function getAuthPassword()
    {
        return $this->contraseña;
    }
}
