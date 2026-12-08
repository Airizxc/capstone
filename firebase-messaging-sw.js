/*
 * Co-Curricular Module - Firebase Service Worker Bootstrap Loader
 * Scope: /sms2-capstone/
 *
 * The actual Service Worker implementation lives inside the
 * Co-Curricular module. This root loader exists only because
 * the Service Worker must remain registered from the project
 * root to preserve the /sms2-capstone/ scope.
 */

importScripts('/sms2-capstone/modules/cocurricular/assets/js/firebase-messaging-sw.js');
