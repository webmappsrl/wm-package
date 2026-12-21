<?php

namespace Wm\WmPackage\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

/**
 * I tipi di ambito ammessi nella tabella `assignables`, e i ruoli ammessi per ciascuno (oc:9158).
 *
 * È l'equivalente di `Relation::enforceMorphMap()` limitato a questa tabella. Quello globale non
 * si può accendere: farebbe fallire ogni modello fuori dalla morphMap del package, a partire
 * dall'`Ente` di forestas, che è proprio uno degli ambiti che vogliamo ammettere.
 *
 * Il package registra l'`App`; uno shard aggiunge i propri dal suo service provider.
 */
class AssignableRegistry
{
    /**
     * Tipo dell'ambito (come lo scrive `getMorphClass()`) => ruoli ammessi su quel tipo.
     *
     * @var array<string, list<string>>
     */
    protected static array $types = [];

    /**
     * Registra un modello come ambito.
     *
     * Il tipo si ricava sempre da `getMorphClass()` e mai da `::class`: per l'`App` la prima
     * restituisce `App\Models\App`, che è l'alias della morphMap, mentre la seconda darebbe la
     * classe reale del package. Due forme diverse della stessa cosa in colonna sono il difetto
     * che `enteables` si porta dietro.
     *
     * @param  class-string<Model>  $model
     * @param  list<string>  $roles  i ruoli ammessi su questo tipo di ambito
     */
    public static function register(string $model, array $roles): void
    {
        static::$types[static::morphClassOf($model)] = $roles;
    }

    /**
     * Il tipo di un modello ricavato dalla morphMap, senza istanziarlo.
     *
     * `(new $model)->getMorphClass()` sarebbe più diretto, ma la registrazione avviene nel
     * `register()` del service provider, e istanziare lì un modello lo fa bootare prima che
     * l'applicazione sia pronta: il suo `boot()` aggancia l'observer a un dispatcher che verrà
     * sostituito, e da quel momento l'observer non riceve più niente. Sull'`App` significava
     * niente rigenerazione del geojson dei POI né degli output delle località al salvataggio —
     * due test del package lo hanno preso, e in produzione sarebbe stato un dato che smette di
     * aggiornarsi senza un errore (oc:9158).
     */
    protected static function morphClassOf(string $model): string
    {
        $alias = array_search($model, Relation::morphMap() ?: [], true);

        return $alias === false ? $model : $alias;
    }

    /**
     * I tipi registrati, con i loro ruoli.
     *
     * @return array<string, list<string>>
     */
    public static function all(): array
    {
        return static::$types;
    }

    public static function isRegistered(string $type): bool
    {
        return array_key_exists($type, static::$types);
    }

    /**
     * Il tipo con cui un modello va scritto in `assignables`.
     */
    public static function typeOf(Model $model): string
    {
        return $model->getMorphClass();
    }

    /**
     * Rifiuta una riga il cui tipo non è registrato, o il cui ruolo non è previsto per quel tipo.
     *
     * Senza il secondo controllo, `role = 'editor'` su un ambito che non prevede quel ruolo è una
     * riga valida per il database che nessuna policy leggerà mai: un diritto che risulta dato e
     * non funziona è peggio di un diritto negato.
     */
    public static function ensureAllowed(string $type, string $role): void
    {
        if (! static::isRegistered($type)) {
            throw new InvalidArgumentException(
                "Il tipo di ambito [{$type}] non è registrato fra gli assignable: va dichiarato con AssignableRegistry::register()."
            );
        }

        if (! in_array($role, static::$types[$type], true)) {
            throw new InvalidArgumentException(
                "Il ruolo [{$role}] non è previsto per l'ambito [{$type}]."
            );
        }
    }

    /**
     * Solo per i test: svuota il registro.
     */
    public static function flush(): void
    {
        static::$types = [];
    }
}
