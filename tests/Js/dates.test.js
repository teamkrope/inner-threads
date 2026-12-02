import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createChatDates, timeLabel } from '../../resources/assets/dom.js';

const now = '2026-12-02T15:00:00.000Z';
const dateLabel = (dates, value, reference = now) => dates.label(value, dates.day(value), dates.day(reference));

test('formats inbox timestamps as a clock time, relative day, or compact date', () => {
    const dates = createChatDates('en-US', { time_zone: 'America/New_York' });
    const today = dates.day(now);
    assert.equal(dates.inboxLabel(now, today), '10:00 AM');
    assert.equal(dates.inboxLabel('2026-12-02T04:59:00Z', today), 'Yesterday');
    assert.equal(dates.inboxLabel('2026-11-30T12:00:00Z', today), 'Monday');
    assert.equal(dates.inboxLabel('2026-11-25T12:00:00Z', today), 'Nov 25');
    assert.equal(dates.inboxLabel('invalid timestamp', today), '');

    const absolute = createChatDates('en-GB', { relative: false, time_zone: 'UTC', format: { dateStyle: 'short' } });
    assert.equal(absolute.inboxLabel(now, absolute.day(now)), '02/12/2026');
});

test('defaults to calendar-day labels and keeps the medium format for older dates', () => {
    const dates = createChatDates('en-US', { time_zone: 'UTC' });
    assert.equal(dateLabel(dates, '2026-12-02T00:00:00Z'), 'Today');
    assert.equal(dateLabel(dates, '2026-12-01T23:59:59Z'), 'Yesterday');
    assert.equal(dateLabel(dates, '2026-11-30T11:00:00Z'), 'Monday');
    assert.equal(dateLabel(dates, '2026-11-26T11:00:00Z'), 'Thursday');
    assert.equal(dateLabel(dates, '2026-11-25T22:59:00Z'), 'Nov 25, 2026');
    assert.equal(dateLabel(dates, '2026-12-03T01:00:00Z'), 'Dec 3, 2026');
    assert.equal(dates.day(null), null);
    assert.equal(dates.day('invalid timestamp'), null);
});

test('compares local dates across midnight and daylight saving changes', () => {
    const dates = createChatDates('en-US', { time_zone: 'America/New_York' });
    assert.equal(dateLabel(dates, '2026-03-08T05:00:00Z', '2026-03-09T04:01:00Z'), 'Yesterday');
    assert.equal(dateLabel(dates, '2026-11-01T04:01:00Z', '2026-11-02T04:50:00Z'), 'Today');
    assert.equal(dates.day('2026-03-09T04:01:00Z') - dates.day('2026-03-08T05:01:00Z'), 1);

    const utc = createChatDates('en-US', { time_zone: 'UTC' });
    assert.equal(dateLabel(utc, '2026-12-02T00:10:00Z', '2026-12-02T05:10:00Z'), 'Today');
    assert.equal(dateLabel(dates, '2026-12-02T00:10:00Z', '2026-12-02T05:10:00Z'), 'Yesterday');
});

test('accepts an absolute format, localized labels, and a shorter weekday window', () => {
    const format = { day: '2-digit', month: '2-digit', year: 'numeric' };
    const absolute = createChatDates('en-GB', { relative: false, time_zone: 'UTC', format });
    assert.equal(dateLabel(absolute, now), '02/12/2026');
    const short = createChatDates('en-GB', { weekday_days: 0, time_zone: 'UTC', format }, { today: 'This day' });
    assert.equal(dateLabel(short, now), 'This day');
    assert.equal(dateLabel(short, '2026-12-01T01:00:00Z'), 'Yesterday');
    assert.equal(dateLabel(short, '2026-11-30T01:00:00Z'), '30/11/2026');
    const french = createChatDates('fr', { time_zone: 'UTC' });
    assert.equal(dateLabel(french, '2026-12-01T01:00:00Z'), 'Hier');
    assert.match(dateLabel(french, '2026-11-30T01:00:00Z'), /^lundi$/i);
    assert.equal(timeLabel(now, 'en-US', { timeStyle: 'short', timeZone: 'America/New_York' }), '10:00 AM');
});

test('falls back for malformed formatting options and time zones', () => {
    const dates = createChatDates('en-US', { relative: false, time_zone: 'Invalid/Zone', format: { dateStyle: 'medium', day: 'numeric' } });
    assert.equal(dates.timeZone, undefined);
    assert.equal(dateLabel(dates, now), timeLabel(now, 'en-US', { dateStyle: 'medium' }));
});
