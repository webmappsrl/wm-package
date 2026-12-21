<?php

declare(strict_types=1);

namespace Wm\WmPackage\Nova\Fields;

use Ebess\AdvancedNovaMediaLibrary\Fields\Images as EbessImages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Laravel\Nova\Fields\Field;
use Laravel\Nova\Fields\Hidden;
use Laravel\Nova\Http\Requests\NovaRequest;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Il campo foto dei contenuti, con il ritaglio che funziona (oc:9184).
 *
 * Il cropper del pacchetto carica l'originale con `crossOrigin="anonymous"`. Il form però ha già
 * scaricato lo stesso URL come miniatura, con un normale `<img>`, e S3 aggiunge
 * `Access-Control-Allow-Origin` solo alle richieste con l'header `Origin`. Il browser riusa la
 * copia in cache, senza quell'header, il controllo CORS fallisce e il cropper si apre vuoto.
 * Con un parametro in più l'URL dell'originale è diverso da quello della miniatura e il browser lo
 * scarica da capo, con l'header.
 *
 * Salvare un ritaglio non modifica la foto: il pacchetto cancella il media e ne crea uno nuovo con
 * le sole proprietà del form. Per non perdere le altre (le chiavi dell'import, il titolo, l'hash
 * delle UGC) ogni foto porta al form il proprio id in un campo nascosto. Il JS del pacchetto copia
 * le proprietà della foto vecchia su quella ritagliata, e così l'id torna al server insieme al file
 * nuovo: il campo ricopia sul media nuovo le proprietà di quello sostituito.
 */
class Images extends EbessImages
{
    /**
     * Il parametro aggiunto all'URL dell'originale che il cropper carica. S3 lo ignora.
     */
    public const ORIGINAL_URL_QUERY = 'wm-crop=1';

    /**
     * La proprietà con cui una foto ritagliata si ricollega a quella che sostituisce. Gira solo
     * fra il form e il server: dopo il salvataggio non resta su nessun media.
     */
    public const SOURCE_MEDIA_ID = 'source_media_id';

    /**
     * L'avviso sotto il campo: il ritaglio sostituisce la foto e l'originale non si recupera.
     */
    public const CROP_WARNING = 'Cropping or rotating a photo replaces it: the original is deleted and cannot be recovered.';

    /**
     * @param  string  $name
     * @param  string|null  $attribute
     */
    public function __construct($name, $attribute = null, ?callable $resolveCallback = null)
    {
        parent::__construct($name, $attribute, $resolveCallback);

        // Anche un campo senza didascalia ha bisogno del campo nascosto.
        $this->customPropertiesFields([]);
        $this->help(__(self::CROP_WARNING));
    }

    /**
     * Il testo di aiuto della Resource, seguito dall'avviso sul ritaglio: senza questo un
     * `->help()` chiamato dopo il costruttore toglierebbe l'avviso.
     *
     * @param  string  $text
     * @return $this
     */
    public function help($text)
    {
        $warning = __(self::CROP_WARNING);
        $text = (string) $text;

        return parent::help($text === '' || $text === $warning ? $warning : $text.'<br>'.$warning);
    }

    /**
     * I campi del form della foto più quello nascosto con l'id.
     *
     * @param  array<int, Field>  $customPropertiesFields
     */
    public function customPropertiesFields(array $customPropertiesFields): self
    {
        $fields = array_values(array_filter(
            $customPropertiesFields,
            fn ($field) => $field->attribute !== self::SOURCE_MEDIA_ID
        ));
        $fields[] = Hidden::make(self::SOURCE_MEDIA_ID, self::SOURCE_MEDIA_ID);

        return parent::customPropertiesFields($fields);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeMedia(Media $media): array
    {
        $data = parent::serializeMedia($media);
        $properties = is_array($data['custom_properties'] ?? null) ? $data['custom_properties'] : [];
        $properties[self::SOURCE_MEDIA_ID] = $media->getKey();
        $data['custom_properties'] = $properties;

        return $data;
    }

    /**
     * Avvolge il salvataggio del pacchetto: prima ricorda le proprietà delle foto del campo, poi
     * le ricopia sulle foto ritagliate.
     *
     * @param  Model&HasMedia  $model
     * @param  mixed  $requestAttribute
     * @param  mixed  $attribute
     */
    protected function fillAttributeFromRequest(NovaRequest $request, $requestAttribute, $model, $attribute)
    {
        $callback = parent::fillAttributeFromRequest($request, $requestAttribute, $model, $attribute);

        if ($attribute === 'ComputedField') {
            return $callback;
        }

        return function () use ($callback, $model, $attribute) {
            $snapshot = $model->getMedia($attribute)
                ->mapWithKeys(fn (Media $media) => [$media->getKey() => (array) $media->custom_properties])
                ->all();

            $callback();

            $this->restoreReplacedMediaProperties($model, $attribute, $snapshot);
        };
    }

    /**
     * Le proprietà di una foto ritagliata: quelle della foto sostituita, tranne i campi del form,
     * più quelle appena inviate. Lo snapshot contiene solo le foto di questo modello e di questa
     * collection, quindi un id di un'altra foto non porta niente.
     *
     * @param  Model&HasMedia  $model
     * @param  array<int|string, array<string, mixed>>  $snapshot
     */
    private function restoreReplacedMediaProperties($model, string $attribute, array $snapshot): void
    {
        $model->load('media');
        $formAttributes = collect($this->customPropertiesFields)->pluck('attribute')->all();

        foreach ($model->getMedia($attribute) as $media) {
            $properties = (array) $media->custom_properties;
            if (! array_key_exists(self::SOURCE_MEDIA_ID, $properties)) {
                continue;
            }

            $sourceId = $properties[self::SOURCE_MEDIA_ID];
            unset($properties[self::SOURCE_MEDIA_ID]);

            if ($sourceId !== null && (int) $sourceId !== $media->getKey() && isset($snapshot[(int) $sourceId])) {
                $media->custom_properties = array_merge(Arr::except($snapshot[(int) $sourceId], $formAttributes), $properties);
                // save(): chi osserva le custom properties, come la card dei sentieri correlati, deve vederle.
                $media->save();

                continue;
            }

            $media->custom_properties = $properties;
            $media->saveQuietly();
        }
    }

    /**
     * Cambia solo `__original__`, che usa il cropper: miniature, dettaglio e lente restano come
     * sono. Gli URL temporanei firmati (`getTemporaryConversionUrls()`) non si toccano: un
     * parametro in più ne invaliderebbe la firma.
     *
     * @return array<string, string>
     */
    public function getConversionUrls(Media $media): array
    {
        $urls = parent::getConversionUrls($media);
        $original = $urls['__original__'];
        $urls['__original__'] = $original.(str_contains($original, '?') ? '&' : '?').self::ORIGINAL_URL_QUERY;

        return $urls;
    }
}
