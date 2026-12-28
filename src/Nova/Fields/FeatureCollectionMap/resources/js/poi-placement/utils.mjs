/**
 * Dal clic sulla mappa di una traccia al form di creazione del POI (oc:9231). Il punto viaggia
 * nella query string, che Nova conserva nella URL ma non inoltra ai campi: lo legge il FormField.
 */

const DECIMALS = 6;

/**
 * @param {string} createUrl
 * @param {{lon: number, lat: number}} point
 * @returns {string}
 */
export function buildCreateUrl(createUrl, { lon, lat }) {
    const [path, query = ''] = createUrl.split('?');
    const params = new URLSearchParams(query);
    params.set('lon', lon.toFixed(DECIMALS));
    params.set('lat', lat.toFixed(DECIMALS));

    return `${path}?${params.toString()}`;
}

/**
 * @param {string} search
 * @returns {{lon: number, lat: number}|null}
 */
export function readPointFromQuery(search) {
    const params = new URLSearchParams(search);
    const lon = coordinate(params.get('lon'), 180);
    const lat = coordinate(params.get('lat'), 90);

    return lon === null || lat === null ? null : { lon, lat };
}

/**
 * La stessa URL senza il punto: una volta letto non deve tornare in un altro form.
 *
 * @param {string} pathname
 * @param {string} search
 * @returns {string}
 */
export function withoutPointParams(pathname, search) {
    const params = new URLSearchParams(search);
    params.delete('lon');
    params.delete('lat');
    const query = params.toString();

    return query === '' ? pathname : `${pathname}?${query}`;
}

/**
 * Il disegno del form: le linee di contesto sotto, il punto sopra. Il contesto è solo sfondo, e
 * non porta link né tooltip.
 *
 * @param {any|null} pointFeature
 * @param {Array<any>} contextFeatures
 * @returns {{type: string, features: Array<any>}|null}
 */
export function mergeContext(pointFeature, contextFeatures) {
    const lines = (Array.isArray(contextFeatures) ? contextFeatures : [])
        .filter((feature) => ['LineString', 'MultiLineString'].includes(feature?.geometry?.type))
        .map((feature) => {
            const { strokeColor, strokeWidth } = feature.properties ?? {};

            return {
                type: 'Feature',
                geometry: feature.geometry,
                properties: {
                    ...(strokeColor !== undefined && { strokeColor }),
                    ...(strokeWidth !== undefined && { strokeWidth }),
                    context: true
                }
            };
        });
    const features = pointFeature ? [...lines, pointFeature] : lines;

    return features.length > 0 ? { type: 'FeatureCollection', features } : null;
}

function coordinate(value, limit) {
    if (value === null || value.trim() === '') {
        return null;
    }
    const number = Number(value);

    return Number.isFinite(number) && Math.abs(number) <= limit ? number : null;
}
