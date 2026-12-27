<?php
// Test-only config: a dummy token and the address of the fake game API.
const API_TOKEN = 'test-token';
define('API_BASE', getenv('FAKE_API_BASE') ?: 'http://127.0.0.1:1/v1');
