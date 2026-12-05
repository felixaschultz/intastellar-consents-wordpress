<?php
if (! defined('ABSPATH')) exit;

/**
 * Encryption at rest for the Intastellar tokens stored in wp_options.
 *
 * The sign-in token is a full Intastellar user token (it reads every organisation the user
 * belongs to), so a copy of the database — a leaked backup, or SQL injection in another
 * plugin — must not be enough to use it. The key is derived from the secret keys in
 * wp-config.php, which are not in the database. Changing those keys makes stored tokens
 * unreadable, which signs the admin out of Intastellar.
 */

if (! function_exists('intastellar_secret_key')) {
    function intastellar_secret_key()
    {
        $material = (defined('AUTH_KEY') ? AUTH_KEY : '') . (defined('SECURE_AUTH_KEY') ? SECURE_AUTH_KEY : '') . (defined('AUTH_SALT') ? AUTH_SALT : '');
        return hash('sha256', $material . '|intastellar-consents', true);
    }
}

if (! function_exists('intastellar_encrypt')) {
    /**
     * @return string "enc:v1:" + base64(iv, tag, ciphertext), or the plain value when OpenSSL is unavailable.
     */
    function intastellar_encrypt($plain)
    {
        $plain = (string) $plain;
        if ($plain === '' || ! function_exists('openssl_encrypt')) {
            return $plain;
        }
        $iv     = random_bytes(12);
        $tag    = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', intastellar_secret_key(), OPENSSL_RAW_DATA, $iv, $tag);
        return $cipher === false ? $plain : 'enc:v1:' . base64_encode($iv . $tag . $cipher);
    }
}

if (! function_exists('intastellar_decrypt')) {
    /**
     * @return string The plain value; '' when it cannot be decrypted (e.g. the wp-config keys changed).
     *                Values stored before encryption was added are returned as they are.
     */
    function intastellar_decrypt($stored)
    {
        $stored = (string) $stored;
        if (strpos($stored, 'enc:v1:') !== 0) {
            return $stored;
        }
        $raw = base64_decode(substr($stored, 7), true);
        if ($raw === false || strlen($raw) < 29 || ! function_exists('openssl_decrypt')) {
            return '';
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', intastellar_secret_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? '' : $plain;
    }
}

if (! function_exists('intastellar_get_secret_option')) {
    function intastellar_get_secret_option($option)
    {
        $stored = (string) get_option($option, '');
        // Stored before encryption was added: encrypt it now.
        if ($stored !== '' && strpos($stored, 'enc:v1:') !== 0 && function_exists('openssl_encrypt')) {
            intastellar_update_secret_option($option, $stored);
        }
        return intastellar_decrypt($stored);
    }
}

if (! function_exists('intastellar_update_secret_option')) {
    function intastellar_update_secret_option($option, $value)
    {
        return update_option($option, intastellar_encrypt($value), false);
    }
}
