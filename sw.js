/*
 * Retired: the one worker lives at /v1/sw (assets/sw.js) and does both jobs —
 * the API pre-answer and the shell cache. It is served by PHP so it can carry
 * `Service-Worker-Allowed: /`.
 *
 * This file stays as a bridge, not as a second worker: a browser that installed
 * the old /sw.js registration keeps polling this URL, and a worker whose script
 * 404s can never update itself. Importing the merged script means that old
 * registration becomes the merged worker on its next update, with no traffic
 * left behind.
 */
importScripts('/v1/sw');
