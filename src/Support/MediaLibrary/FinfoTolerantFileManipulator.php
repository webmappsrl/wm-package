<?php

declare(strict_types=1);

namespace Wm\WmPackage\Support\MediaLibrary;

use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * FileManipulator di medialibrary che non fallisce sul warning di finfo (oc:9141).
 *
 * Alcune foto hanno un Exif che fa emettere a libmagic il warning
 * `finfo_file(): Failed identify data ... name use count (50) exceeded`. Con
 * spatie/image < 3.9.10 la chiamata a `finfo_file()` è senza `@`: Laravel
 * converte il warning in `ErrorException` e la conversion fallisce (la
 * correzione upstream richiede PHP 8.4). Con versioni >= 3.9.10 il warning
 * arriva comunque al gestore, che lo ignora senza effetti.
 *
 * Per la durata di `performConversions()` si installa un gestore che scarta solo
 * quel warning e inoltra ogni altro errore al gestore precedente. Con le
 * versioni vecchie di spatie/image la rotazione secondo l'Exif non viene
 * applicata alla foto, perché la lettura del tipo MIME fallisce: la
 * conversion però va a termine.
 */
class FinfoTolerantFileManipulator extends FileManipulator
{
    public const IGNORED_WARNING_PREFIX = 'finfo_file(): Failed identify data';

    public function performConversions(ConversionCollection $conversions, Media $media, bool $onlyMissing = false): self
    {
        $previous = set_error_handler(
            function (int $level, string $message, string $file = '', int $line = 0) use (&$previous): bool {
                if ($level === E_WARNING && str_starts_with($message, self::IGNORED_WARNING_PREFIX)) {
                    return true;
                }

                // Il gestore di Laravel restituisce null quando ha già trattato l'errore
                // (deprecation, warning soppresso con `@`): solo un `false` esplicito
                // lascia correre anche il gestore standard di PHP.
                return $previous !== null ? $previous($level, $message, $file, $line) !== false : false;
            }
        );

        try {
            parent::performConversions($conversions, $media, $onlyMissing);

            return $this;
        } finally {
            restore_error_handler();
        }
    }
}
