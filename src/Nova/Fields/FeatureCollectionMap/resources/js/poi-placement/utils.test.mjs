import { describe, expect, it } from 'vitest';
import { buildCreateUrl, mergeContext, readPointFromQuery, withoutPointParams } from './utils.mjs';

describe('buildCreateUrl', () => {
    it('adds the clicked point to the url of the creation form', () => {
        const url = buildCreateUrl('/resources/ec-pois/new?viaResource=ec-tracks&viaResourceId=12', {
            lon: 9.12345678,
            lat: 40.1
        });
        const params = new URL(url, 'https://example.test').searchParams;

        expect(url.startsWith('/resources/ec-pois/new?')).toBe(true);
        expect(params.get('viaResource')).toBe('ec-tracks');
        expect(params.get('viaResourceId')).toBe('12');
        expect(params.get('lon')).toBe('9.123457');
        expect(params.get('lat')).toBe('40.100000');
        expect(params.has('viaRelationship')).toBe(false);
    });
});

describe('readPointFromQuery', () => {
    it('reads the point', () => {
        expect(readPointFromQuery('?lon=9.5&lat=40.25')).toEqual({ lon: 9.5, lat: 40.25 });
    });

    it.each(['', '?lon=9.5', '?lon=&lat=', '?lon=abc&lat=40', '?lon=181&lat=40', '?lon=9&lat=-91', '?lon=9x&lat=40'])(
        'gives nothing for %s',
        (search) => {
            expect(readPointFromQuery(search)).toBeNull();
        }
    );
});

describe('withoutPointParams', () => {
    it('drops only the point', () => {
        expect(withoutPointParams('/nova/resources/ec-pois/new', '?viaResource=ec-tracks&lon=9&lat=40&viaResourceId=1')).toBe(
            '/nova/resources/ec-pois/new?viaResource=ec-tracks&viaResourceId=1'
        );
        expect(withoutPointParams('/nova/resources/ec-pois/new', '?lon=9&lat=40')).toBe('/nova/resources/ec-pois/new');
    });
});

describe('mergeContext', () => {
    const point = { type: 'Feature', geometry: { type: 'Point', coordinates: [9, 40] }, properties: {} };
    const line = {
        type: 'Feature',
        geometry: { type: 'MultiLineString', coordinates: [[[9, 40], [9.1, 40.1]]] },
        properties: { id: 3, strokeColor: 'red', link: '/somewhere', tooltip: 'x' }
    };
    const otherPoi = { type: 'Feature', geometry: { type: 'Point', coordinates: [8, 39] }, properties: { id: 4 } };

    it('keeps only the lines as background and puts the point last', () => {
        const merged = mergeContext(point, [line, otherPoi]);

        expect(merged.features).toHaveLength(2);
        expect(merged.features[0].properties).toEqual({ strokeColor: 'red', context: true });
        expect(merged.features[1]).toEqual(point);
    });

    it('keeps the track when there is no valid point', () => {
        expect(mergeContext(null, [line]).features).toHaveLength(1);
    });

    it('gives nothing to draw without point and context', () => {
        expect(mergeContext(null, [])).toBeNull();
    });
});
