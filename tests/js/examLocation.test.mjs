import test from 'node:test';
import assert from 'node:assert/strict';
import { requestExamLocation } from '../../resources/js/examLocation.js';

test('requests a fresh position and preserves zero-valued coordinates', async () => {
    let options;
    const result = await requestExamLocation({ getCurrentPosition(success, _error, value) {
        options = value;
        success({ coords: { latitude: 0, longitude: 0, accuracy: 0 } });
    } });
    assert.deepEqual(result, { status: 'granted', latitude: 0, longitude: 0, accuracy_m: 0 });
    assert.equal(options.maximumAge, 0);
    assert.equal(options.timeout, 15000);
});

test('denied, unavailable and timed out locations remain failures', async () => {
    for (const [code, status] of [[1, 'denied'], [2, 'unavailable'], [3, 'timeout']]) {
        await assert.rejects(requestExamLocation({ getCurrentPosition(_success, error) { error({ code }); } }), (error) => error.locationStatus === status);
    }
});

test('unsupported browsers and invalid coordinates never grant location access', async () => {
    await assert.rejects(requestExamLocation(null), (error) => error.locationStatus === 'unsupported');
    await assert.rejects(requestExamLocation({ getCurrentPosition(success) { success({ coords: { latitude: 91, longitude: 0, accuracy: 1 } }); } }), (error) => error.locationStatus === 'unavailable');
});
