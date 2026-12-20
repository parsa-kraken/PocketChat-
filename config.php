<?php
declare(strict_types=1);

const APP_NAME = 'PocketChat';
const APP_VERSION = '2.5.3';

// Each packaged release gets a clean, isolated data namespace. A new release
// never reuses the previous release's users, messages, uploads or app key.
const APP_DATA_GENERATION = 'release-' . APP_VERSION;

// Optional exact IPs of reverse proxies that overwrite forwarded-protocol headers.
// Leave empty on normal DirectAdmin/Apache/LiteSpeed installations.
const TRUSTED_PROXY_IPS = [];

// Keep all mutable and sensitive application data outside the public web root.
// DirectAdmin normally maps public_html to its parent domain directory, so this
// path remains writable by the same hosting user without exposing files to HTTP.
const PRIVATE_DIR = __DIR__ . '/../.pocketchat_private';
const APP_DATA_DIR = PRIVATE_DIR . '/releases/' . APP_DATA_GENERATION;
const DB_PATH = APP_DATA_DIR . '/chat.sqlite';
const UPLOAD_DIR = APP_DATA_DIR . '/uploads';
const APP_KEY_PATH = APP_DATA_DIR . '/.app-key';

const MAX_UPLOAD_BYTES = 25 * 1024 * 1024; // Shared-hosting friendly 25 MB limit.
const SESSION_NAME = 'pocketchat';
const SESSION_IDLE_SECONDS = 30 * 60;       // 30 minutes of inactivity.
const SESSION_ABSOLUTE_SECONDS = 7 * 86400; // 7 days maximum session lifetime.
const AUTH_RATE_WINDOW_SECONDS = 600;
const AUTH_RATE_MAX_ATTEMPTS = 5;
