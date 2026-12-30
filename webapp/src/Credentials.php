<?php

/** Le credenziali dell'account ridotte a un'impronta, per la sessione (Auth), i browser noti e i gettoni dell'app. */
final class Credentials
{
    /**
     * Impronta delle credenziali con cui la sessione è stata aperta. Fa due cose:
     *  - cambiando la password cambia, quindi le altre sessioni si chiudono;
     *  - distingue le sessioni di OrbitalEye. Le applicazioni PHP dello stesso
     *    server tengono le sessioni nella stessa cartella: bastava presentare
     *    qui l'id di una sessione di un'altra, con un suo "user_id", per
     *    entrare senza password.
     */
    public static function fingerprint(array $user): string
    {
        return hash_hmac('sha256', $user['id'] . '|' . $user['password_hash'], 'orbitaleye-session');
    }
}
