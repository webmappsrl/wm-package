/**
 * Icone dei punti sulla mappa (oc:9231). Ogni feature porta solo il nome dell'icona
 * (`pointIcon`), il colore del cerchio (`pointIconColor`) e del contorno (`pointStrokeColor`): i disegni
 * si chiedono una volta sola all'endpoint `point-icons`, perché il GeoJSON si riscarica ogni 2 secondi.
 */

const DATA_URI_PREFIX = 'data:image/svg+xml;charset=utf-8,';
const CANVAS = 1024;
const ICON_SCALE = 0.56;
// Parte colorata del disegno: il resto è il contorno, come nei punti senza icona.
const FILL_SCALE = 0.84;

/**
 * I nomi da chiedere al server, senza ripetizioni. In `cache` un nome che il set non ha vale
 * `null`: resta un cerchio e non si richiede più.
 *
 * @param {Array<any>} features
 * @param {Record<string, string|null>} cache
 * @returns {string[]}
 */
export function missingIconNames(features, cache) {
    const names = (Array.isArray(features) ? features : [])
        .map((feature) => feature?.properties?.pointIcon)
        .filter((name) => typeof name === 'string' && name !== '' && !(name in cache));

    return [...new Set(names)];
}

/**
 * L'icona in bianco sopra un cerchio del colore dato, con il contorno.
 *
 * @param {string|null} svg
 * @param {string} color
 * @param {string} [borderColor]
 * @returns {string|null}
 */
export function pointIconDataUri(svg, color, borderColor) {
    const match = typeof svg === 'string' ? svg.match(/<svg[^>]*viewBox="0 0 (\d+) \d+"[^>]*>([\s\S]*)<\/svg>/) : null;
    if (!match) {
        return null;
    }
    const size = Number(match[1]) || CANVAS;
    const half = size / 2;
    const offset = (size * (1 - ICON_SCALE)) / 2;
    const attribute = (value) => String(value).replace(/["<>&]/g, '');
    const fill = attribute(color || 'darkorange');
    const border = attribute(borderColor || 'white');
    const drawing =
        `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${size} ${size}" width="48" height="48">` +
        `<circle fill="${border}" cx="${half}" cy="${half}" r="${half}"/>` +
        `<circle fill="${fill}" cx="${half}" cy="${half}" r="${half * FILL_SCALE}"/>` +
        `<g fill="white" transform="translate(${offset} ${offset}) scale(${ICON_SCALE})">${match[2]}</g></svg>`;

    return DATA_URI_PREFIX + encodeURIComponent(drawing);
}

/**
 * Ordine di disegno di un punto: il numero più alto sta sopra. Senza `pointZIndex` vale l'ordine
 * delle feature.
 *
 * @param {any} properties
 * @returns {number|undefined}
 */
export function pointZIndex(properties) {
    return Number.isFinite(properties?.pointZIndex) ? properties.pointZIndex : undefined;
}

/**
 * Impronta del GeoJSON per il polling: numero e id delle feature, più icona e colori dei punti,
 * così la mappa si aggiorna anche quando a un POI cambia solo il type.
 *
 * @param {any} data
 * @returns {string}
 */
export function geojsonHash(data) {
    const features = Array.isArray(data?.features) ? data.features : [];
    const parts = features
        .map((feature) => {
            const properties = feature?.properties ?? {};
            const id = properties.model_id || properties.id || feature?.id;
            if (id == null) {
                return null;
            }

            return [
                id,
                properties.pointIcon,
                properties.pointIconColor,
                properties.pointFillColor,
                properties.pointStrokeColor
            ].join(':');
        })
        .filter((part) => part !== null)
        .sort();

    return `${features.length}-${parts.join(',')}`;
}
