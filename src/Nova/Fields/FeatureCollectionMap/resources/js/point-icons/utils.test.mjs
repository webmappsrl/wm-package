import { describe, expect, it } from 'vitest';
import { geojsonHash, missingIconNames, pointIconDataUri, pointZIndex } from './utils.mjs';

const poi = (id, pointIcon, pointIconColor = 'darkorange') => ({
    type: 'Feature',
    geometry: { type: 'Point', coordinates: [9, 40] },
    properties: { id, pointIcon, pointIconColor }
});
const collection = (...features) => ({ type: 'FeatureCollection', features });

describe('geojsonHash', () => {
    it('changes when the icon of a poi changes and the ids do not', () => {
        expect(geojsonHash(collection(poi(1, 'txn-a')))).not.toBe(geojsonHash(collection(poi(1, 'txn-b'))));
    });

    it('changes when only the fill or the border of a point without icon changes', () => {
        const point = (style) => collection({ type: 'Feature', properties: { id: 1, ...style } });

        expect(geojsonHash(point({ pointFillColor: '#111111' }))).not.toBe(geojsonHash(point({ pointFillColor: '#222222' })));
        expect(geojsonHash(point({ pointStrokeColor: '#111111' }))).not.toBe(geojsonHash(point({ pointStrokeColor: '#222222' })));
    });

    it('changes when only the icon color changes', () => {
        expect(geojsonHash(collection(poi(1, 'txn-a')))).not.toBe(
            geojsonHash(collection(poi(1, 'txn-a', '#ff0000')))
        );
    });

    it('does not depend on the order of the features', () => {
        expect(geojsonHash(collection(poi(1, 'txn-a'), poi(2, null)))).toBe(
            geojsonHash(collection(poi(2, null), poi(1, 'txn-a')))
        );
    });

    it('accepts an empty or missing collection', () => {
        expect(geojsonHash(null)).toBe(geojsonHash({ features: [] }));
    });
});

describe('missingIconNames', () => {
    it('lists each name once and skips the ones already asked for', () => {
        const features = collection(poi(1, 'txn-a'), poi(2, 'txn-a'), poi(3, 'txn-b'), poi(4, null)).features;

        expect(missingIconNames(features, { 'txn-b': '<svg/>' })).toEqual(['txn-a']);
    });

    it('does not ask again for a name the set does not have', () => {
        expect(missingIconNames([poi(1, 'txn-a')], { 'txn-a': null })).toEqual([]);
    });
});

describe('pointIconDataUri', () => {
    const svg = '<svg viewBox="0 0 1024 1024" xmlns="http://www.w3.org/2000/svg"><path d="M0 0"></path></svg>';

    it('draws the icon in white over a circle of the given color', () => {
        const uri = pointIconDataUri(svg, '#ff0000');
        const decoded = decodeURIComponent(uri.replace('data:image/svg+xml;charset=utf-8,', ''));

        expect(uri).not.toContain('#');
        expect(decoded).toContain('fill="#ff0000"');
        expect(decoded).toContain('<path d="M0 0"></path>');
        expect(decoded).toContain('viewBox="0 0 1024 1024"');
    });

    it('has a white border, like the points without an icon', () => {
        const decoded = decodeURIComponent(pointIconDataUri(svg, '#ff0000'));

        expect(decoded).toMatch(/<circle fill="white"[^>]*r="512"\/><circle fill="#ff0000"/);
    });

    it('draws the border in the given color', () => {
        const decoded = decodeURIComponent(pointIconDataUri(svg, '#ff0000', '#000000'));

        expect(decoded).toMatch(/<circle fill="#000000"[^>]*r="512"\/><circle fill="#ff0000"/);
    });

    it('gives nothing without a usable svg', () => {
        expect(pointIconDataUri(null, '#ff0000')).toBeNull();
        expect(pointIconDataUri('not an svg', '#ff0000')).toBeNull();
    });
});

describe('pointZIndex', () => {
    it('uses the number of the feature', () => {
        expect(pointZIndex({ pointZIndex: 1 })).toBe(1);
    });

    it('is undefined without a valid number, so the drawing order stays the usual one', () => {
        expect(pointZIndex({})).toBeUndefined();
        expect(pointZIndex({ pointZIndex: 'x' })).toBeUndefined();
        expect(pointZIndex(undefined)).toBeUndefined();
    });
});
