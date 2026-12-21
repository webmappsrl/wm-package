<?php

declare(strict_types=1);

namespace Wm\WmPackage\Nova\Fields;

use Ebess\AdvancedNovaMediaLibrary\Fields\Images as EbessImages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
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
     * Se il campo porta l'id della foto nel form. Solo i campi con didascalia, autore e crediti:
     * negli altri il campo nascosto farebbe comparire una matita che apre un form vuoto.
     */
    private bool $carriesSourceMediaId = false;

    /**
     * @param  string  $name
     * @param  string|null  $attribute
     */
    public function __construct($name, $attribute = null, ?callable $resolveCallback = null)
    {
        parent::__construct($name, $attribute, $resolveCallback);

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
     * I campi del form della foto più quello nascosto con l'id, se ce n'è almeno uno.
     *
     * @param  array<int, Field>  $customPropertiesFields
     */
    public function customPropertiesFields(array $customPropertiesFields): self
    {
        $fields = array_values(array_filter(
            $customPropertiesFields,
            fn ($field) => $field->attribute !== self::SOURCE_MEDIA_ID
        ));
        $this->carriesSourceMediaId = $fields !== [];
        if ($this->carriesSourceMediaId) {
            $fields[] = Hidden::make(self::SOURCE_MEDIA_ID, self::SOURCE_MEDIA_ID);
        }

        return parent::customPropertiesFields($fields);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeMedia(Media $media): array
    {
        $data = parent::serializeMedia($media);
        if (! $this->carriesSourceMediaId) {
            return $data;
        }

        $properties = is_array($data['custom_properties'] ?? null) ? $data['custom_properties'] : [];
        $properties[self::SOURCE_MEDIA_ID] = $media->getKey();
        $data['custom_properties'] = $properties;

        return $data;
    }

    /**
     * Avvolge il salvataggio del pacchetto.
     *
     * Prima toglie dalla richiesta gli id delle foto: il pacchetto salverebbe la chiave su ogni
     * foto, e il cambio di `custom_properties` farebbe partire gli observer dei media a ogni
     * salvataggio del form, anche senza ritaglio. Poi, dopo il salvataggio, ricopia sulle foto
     * ritagliate le proprietà di quelle sostituite.
     *
     * @param  Model&HasMedia  $model
     * @param  mixed  $requestAttribute
     * @param  mixed  $attribute
     */
    protected function fillAttributeFromRequest(NovaRequest $request, $requestAttribute, $model, $attribute)
    {
        $callback = parent::fillAttributeFromRequest($request, $requestAttribute, $model, $attribute);

        if ($attribute === 'ComputedField' || ! $this->carriesSourceMediaId) {
            return $callback;
        }

        return function () use ($callback, $request, $requestAttribute, $model, $attribute) {
            $snapshot = $model->getMedia($attribute)
                ->mapWithKeys(fn (Media $media) => [$media->getKey() => (array) $media->custom_properties])
                ->all();
            $sourceIds = $this->pullSourceMediaIds($request, (string) $requestAttribute, (string) $attribute);

            $callback();

            $this->restoreReplacedMediaProperties($model, (string) $attribute, $sourceIds, $snapshot);
        };
    }

    /**
     * Toglie `source_media_id` dalle proprietà inviate e lo restituisce per posizione: la n-esima
     * voce corrisponde alla n-esima foto dopo il salvataggio, perché il pacchetto le ordina con
     * lo stesso indice della richiesta (`Media::setOrder()`).
     *
     * @return list<int|null>
     */
    private function pullSourceMediaIds(NovaRequest $request, string $requestAttribute, string $attribute): array
    {
        $propertiesKey = str_replace($attribute, '__media-custom-properties__.'.$attribute, $requestAttribute);
        $mediaKey = str_replace($attribute, '__media__.'.$attribute, $requestAttribute);

        $properties = $request->input($propertiesKey);
        $properties = is_array($properties) ? $properties : [];
        $data = $request[$mediaKey] ?? [];
        $indexes = array_keys(is_array($data) ? $data : []);
        sort($indexes);

        $sourceIds = [];
        foreach ($indexes as $index) {
            $id = $properties[$index][self::SOURCE_MEDIA_ID] ?? null;
            $sourceIds[] = is_numeric($id) ? (int) $id : null;
        }

        foreach (array_keys($properties) as $index) {
            if (is_array($properties[$index])) {
                unset($properties[$index][self::SOURCE_MEDIA_ID]);
            }
        }
        $root = Str::before($propertiesKey, '.');
        $tree = $request->input($root);
        $tree = is_array($tree) ? $tree : [];
        Arr::set($tree, Str::after($propertiesKey, '.'), $properties);
        $request->merge([$root => $tree]);

        return $sourceIds;
    }

    /**
     * Le proprietà di una foto ritagliata: quelle della foto sostituita, tranne i campi del form,
     * più quelle appena inviate. Lo snapshot contiene solo le foto di questo modello e di questa
     * collection, quindi un id di un'altra foto non porta niente.
     *
     * @param  Model&HasMedia  $model
     * @param  list<int|null>  $sourceIds
     * @param  array<int|string, array<string, mixed>>  $snapshot
     */
    private function restoreReplacedMediaProperties($model, string $attribute, array $sourceIds, array $snapshot): void
    {
        $model->load('media');
        $photos = $model->getMedia($attribute)->values();
        // Se le foto salvate non corrispondono alla richiesta, l'accoppiamento per posizione
        // non è affidabile: meglio non ricopiare niente che ricopiare sulla foto sbagliata.
        if ($photos->count() !== count($sourceIds)) {
            return;
        }

        $formAttributes = collect($this->customPropertiesFields)->pluck('attribute')->all();

        foreach ($photos as $position => $media) {
            $sourceId = $sourceIds[$position];
            if ($sourceId === null || $sourceId === $media->getKey() || ! isset($snapshot[$sourceId])) {
                continue;
            }

            $media->custom_properties = array_merge(
                Arr::except($snapshot[$sourceId], $formAttributes),
                (array) $media->custom_properties,
            );
            // save(): chi osserva le custom properties, come la card dei sentieri correlati, deve vederle.
            $media->save();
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
