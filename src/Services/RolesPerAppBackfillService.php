<?php

namespace Wm\WmPackage\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Wm\WmPackage\Models\App;

/**
 * Decide su quale app sta ogni assegnazione di ruolo già esistente (oc:9209).
 *
 * Sta fuori dalla migration perché una migration non si può provare: la suite crea lo schema su
 * tabelle vuote, quindi il passaggio che conta — righe scritte nel modello vecchio — non verrebbe
 * mai esercitato. Qui invece si scrivono le righe, si chiama questo, si guarda cosa è successo.
 *
 * Serve anche dopo. Quali ruoli restringono per app si ricava dai loro permessi, quindi dare un
 * permesso `manage-*` a un ruolo che prima non ne aveva sposta tutte le sue righe nel genere
 * sbagliato. `pendingRows()` le elenca, e si può chiamare quando si vuole.
 */
class RolesPerAppBackfillService
{
    /**
     * Dove va ogni riga di `model_has_roles`, senza scrivere niente.
     *
     * @return Collection<int, \stdClass> righe con `app_id` calcolato, o nullo se non derivabile
     */
    public function plan(): Collection
    {
        $contentRoleIds = $this->contentRoleIds();
        $soleAppId = $this->soleAppId();

        return DB::table('model_has_roles as mhr')
            ->join('roles as r', 'r.id', '=', 'mhr.role_id')
            ->select('mhr.role_id', 'mhr.model_id', 'mhr.model_type', 'r.name as role_name')
            ->get()
            ->map(function ($row) use ($contentRoleIds, $soleAppId) {
                // Un ruolo che non restringe non sta su nessuna app in particolare: dirlo è
                // più vero che sceglierne una, e non lo lega a un'app che può sparire.
                $row->app_id = ! $contentRoleIds->contains($row->role_id)
                    ? App::ANY
                    : ($soleAppId ?? $this->ownedAppIds($row->model_id, $row->model_type)->first());

                return $row;
            });
    }

    /**
     * Le righe che il backfill non sa dove mettere: un ruolo di contenuto a chi non possiede
     * nessuna app. Nessuno gliel'ha tolto, semplicemente non dà accesso a niente.
     *
     * @return Collection<int, \stdClass>
     */
    public function pendingRows(): Collection
    {
        return $this->plan()->filter(fn ($row) => $row->app_id === null)->values();
    }

    /**
     * Scrive le app sulle righe esistenti, una riga per ogni app su cui il ruolo vale.
     *
     * Non è un UPDATE: chi possiede tre app e ha un ruolo di contenuto ne esce con tre righe,
     * perché quel ruolo lo esercita su tutte e tre.
     *
     * @return int quante righe risultano scritte
     *
     * @throws \RuntimeException se qualche riga non è derivabile, o se qualcuna è andata persa
     */
    public function run(): int
    {
        $pending = $this->pendingRows();

        if ($pending->isNotEmpty()) {
            throw new \RuntimeException($this->pendingMessage($pending));
        }

        $before = DB::table('model_has_roles')
            ->select('role_id', 'model_id', 'model_type')->get()
            ->map(fn ($r) => "{$r->role_id}|{$r->model_id}|{$r->model_type}")->sort()->values();

        $contentRoleIds = $this->contentRoleIds();
        $rows = [];

        foreach ($this->plan() as $row) {
            $appIds = $contentRoleIds->contains($row->role_id)
                ? $this->ownedAppIds($row->model_id, $row->model_type)
                : collect([App::ANY]);

            foreach ($appIds->isEmpty() ? collect([$row->app_id]) : $appIds as $appId) {
                $rows[] = [
                    'app_id' => $appId,
                    'role_id' => $row->role_id,
                    'model_id' => $row->model_id,
                    'model_type' => $row->model_type,
                ];
            }
        }

        DB::table('model_has_roles')->delete();
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('model_has_roles')->insert($chunk);
        }

        // Il controllo che conta: nessuno deve uscire da qui con meno ruoli di prima. Una
        // derivazione sbagliata toglie un accesso senza dare errori, e ce ne si accorge
        // quando qualcuno non riesce più a entrare.
        $after = DB::table('model_has_roles')
            ->select('role_id', 'model_id', 'model_type')->get()
            ->map(fn ($r) => "{$r->role_id}|{$r->model_id}|{$r->model_type}")->unique()->sort()->values();

        $lost = $before->unique()->diff($after);

        throw_if($lost->isNotEmpty(), \RuntimeException::class,
            'Backfill dei ruoli per app: '.$lost->count().' coppie utente-ruolo sono andate perse ('
            .$lost->take(5)->implode(', ').'). Niente è stato salvato.');

        return count($rows);
    }

    /**
     * I ruoli che restringono per app: portano almeno un permesso sui contenuti **e** non
     * scavalcano le policy.
     *
     * Si ricava dai permessi, non da un elenco scritto a mano: un elenco andrebbe aggiornato a
     * ogni ruolo nuovo di uno shard, e chi lo aggiunge non sa che esiste.
     *
     * La seconda metà non è un dettaglio. `Administrator` ha tutti i permessi `manage-*`, ma
     * `AuthorizesViaBypassRoles` gli dà ogni cosa su ogni app senza nemmeno guardare: legarlo
     * a un'app scriverebbe una restrizione che nessun codice applica, e la perderebbe se
     * quell'app venisse cancellata.
     *
     * @return Collection<int, int>
     */
    public function contentRoleIds(): Collection
    {
        return DB::table('role_has_permissions as rhp')
            ->join('permissions as p', 'p.id', '=', 'rhp.permission_id')
            ->join('roles as r', 'r.id', '=', 'rhp.role_id')
            ->where('p.name', 'like', 'manage-%')
            ->whereNotIn('r.name', static::bypassRoleNames())
            ->distinct()
            ->pluck('rhp.role_id');
    }

    /**
     * I ruoli che scavalcano le policy, e che quindi non sono mai ristretti a un'app.
     *
     * @return array<int, string>
     */
    public static function bypassRoleNames(): array
    {
        return ['Administrator'];
    }

    /** @return Collection<int, int> */
    protected function ownedAppIds(int|string $modelId, string $modelType): Collection
    {
        if (! is_a($modelType, Model::class, true)) {
            return collect();
        }

        return DB::table('apps')->where('user_id', $modelId)->pluck('id');
    }

    protected function soleAppId(): ?int
    {
        return DB::table('apps')->count() === 1
            ? (int) DB::table('apps')->value('id')
            : null;
    }

    protected function pendingMessage(Collection $pending): string
    {
        $lines = $pending->map(function ($row) {
            $email = DB::table('users')->where('id', $row->model_id)->value('email') ?? '?';

            return "  - {$email} → {$row->role_name}";
        })->implode(PHP_EOL);

        return 'Backfill dei ruoli per app: '.$pending->count().' assegnazioni non si sanno '
            ."derivare, perché l'utente non possiede nessuna app:".PHP_EOL.$lines.PHP_EOL
            .'Niente è stato scritto. Decidete su quale app valgono, o toglietele, e rilanciate.';
    }
}
