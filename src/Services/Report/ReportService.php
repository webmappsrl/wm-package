<?php

namespace Wm\WmPackage\Services\Report;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Models\User;

/**
 * Salvataggio delle segnalazioni degli utenti e legame con l'utente (oc:9129).
 */
class ReportService
{
    /**
     * Content type salvato per ogni estensione ammessa: deriva dall'estensione
     * validata, mai da quanto dichiara il client.
     */
    public const CONTENT_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'heic' => 'image/heic',
        'pdf' => 'application/pdf',
        'gpx' => 'application/gpx+xml',
        'kml' => 'application/vnd.google-earth.kml+xml',
    ];

    /**
     * Salva una segnalazione già validata con il suo form.
     *
     * @param  array  $form  il form usato, copiato in `form_schema`
     * @param  array  $data  i valori dei campi non file
     * @param  array<string, array<UploadedFile>>  $files  gli allegati per nome del campo file
     * @param  User|null  $user  l'utente autenticato con JWT, se c'è
     */
    public function store(App $app, array $form, array $data, array $files, ?User $user): Report
    {
        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = Str::lower(trim($data['email']));
        }

        $data = $this->normalizeCheckboxes($form, $data);

        $userId = $user !== null ? $user->id : $this->userIdByEmail($data['email'] ?? null);

        /** @var array<Media> $added */
        $added = [];

        try {
            return DB::transaction(function () use ($app, $form, $data, $files, $userId, &$added) {
                $report = Report::create([
                    'app_id' => $app->id,
                    ...$this->reportableReference($form, $data),
                    'user_id' => $userId,
                    'form_id' => $form['id'],
                    'form_schema' => $form,
                    'data' => $data,
                ]);

                foreach ($files as $field => $uploads) {
                    foreach ((array) $uploads as $file) {
                        $added[] = $this->addAttachment($report, (string) $field, $file);
                    }
                }

                return $report;
            });
        } catch (Throwable $e) {
            // la transazione ha tolto le righe: si tolgono anche i file già scritti sul disco
            foreach ($added as $media) {
                try {
                    app(Filesystem::class)->removeAllFiles($media);
                } catch (Throwable) {
                    // il file resta orfano, ma l'errore da riportare è quello originale
                }
            }

            throw $e;
        }
    }

    /**
     * Lega all'utente le segnalazioni senza utente con la sua email (senza
     * distinzione di maiuscole). Restituisce quante ne ha legate.
     */
    public function linkUsersByEmail(User $user): int
    {
        if (empty($user->email)) {
            return 0;
        }

        return Report::query()
            ->whereNull('user_id')
            ->whereRaw("lower(data->>'email') = ?", [Str::lower(trim($user->email))])
            ->update(['user_id' => $user->id]);
    }

    private function userIdByEmail(mixed $email): ?int
    {
        if (! is_string($email) || $email === '') {
            return null;
        }

        return User::query()->whereRaw('lower(email) = ?', [$email])->value('id');
    }

    /**
     * Ogni campo `checkbox` del form finisce nel contenuto come booleano: true se
     * spuntato (`1`, `true`, `on`, `yes`), false altrimenti, anche quando il campo
     * non è arrivato. Così il contenuto salvato dice sempre se l'utente ha
     * spuntato, e non solo quando l'ha fatto.
     */
    private function normalizeCheckboxes(array $form, array $data): array
    {
        foreach ($form['fields'] ?? [] as $field) {
            if (($field['type'] ?? null) === 'checkbox' && is_string($field['name'] ?? null)) {
                $data[$field['name']] = ReportFormRules::checkboxValue($data[$field['name']] ?? null) === true;
            }
        }

        return $data;
    }

    /**
     * Il riferimento polimorfico al contenuto scelto nel campo `reportable`, se
     * il form lo ha e il valore non è vuoto: tipo dal `getMorphClass()` del
     * modello dell'alias, id dal valore. Altrimenti entrambi null.
     *
     * @return array{reportable_type: string|null, reportable_id: int|null}
     */
    private function reportableReference(array $form, array $data): array
    {
        foreach ($form['fields'] ?? [] as $field) {
            if (($field['type'] ?? null) !== 'reportable' || empty($data[$field['name']])) {
                continue;
            }

            $class = Report::reportableModelFor($field['model'] ?? null);

            if ($class !== null) {
                return ['reportable_type' => (new $class)->getMorphClass(), 'reportable_id' => (int) $data[$field['name']]];
            }
        }

        return ['reportable_type' => null, 'reportable_id' => null];
    }

    /**
     * Aggiunge un allegato alla collection `default`: nome del file ricavato
     * dal nome originale ripulito più l'estensione validata, content type
     * dall'estensione, campo di provenienza nella custom property `field`.
     */
    private function addAttachment(Report $report, string $field, UploadedFile $file): Media
    {
        $extension = Str::lower($file->getClientOriginalExtension());
        $contentType = self::CONTENT_TYPES[$extension] ?? 'application/octet-stream';
        $base = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        $base = $base !== '' ? Str::limit($base, 100, '') : 'file';

        $media = $report->addMedia($file)
            ->usingName($base)
            ->usingFileName("{$base}.{$extension}")
            ->withCustomProperties(['field' => $field])
            ->addCustomHeaders(['ContentType' => $contentType])
            ->toMediaCollection('default');

        $media->mime_type = $contentType;
        // nessun autore sul media, nemmeno l'utente della segnalazione: la FK
        // media.user_id cancella in cascata, e la cancellazione di quell'utente (o del
        // proprietario dell'App, che l'observer dei media metterebbe) porterebbe via gli
        // allegati lasciando i file orfani nel bucket. L'autore si legge da reports.user_id
        $media->user_id = null;
        $media->saveQuietly();

        return $media;
    }
}
