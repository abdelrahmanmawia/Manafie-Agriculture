<?php

namespace App\Services;

use RuntimeException;

/**
 * Encrypts the database backups so that only the office PC can read them (config backup.public_key).
 *
 * The server holds only the public key: it can write a backup it can no longer read, so a stolen
 * server or a copied backup file gives nothing. The key pair is made once on the office PC
 * (`php artisan db:cles-sauvegarde`), which keeps the private half; `php artisan db:dechiffrer`
 * gives back the .sql.gz.
 *
 * File: MAGIC, the length (2 bytes) then the stream key sealed to the public key
 * (sodium_crypto_box_seal), the secretstream header, then chunks of CHUNK bytes each prefixed by
 * its length (4 bytes), the last one tagged final — a file cut short or altered is refused.
 */
class SauvegardeChiffree
{
    public const MAGIC = "MNFSAV1\n";

    public const EXTENSION = '.enc';

    private const CHUNK = 1048576;

    /** @return array{0: string, 1: string} [public key, key pair] in base64; the pair stays on the office PC. */
    public static function genererCles(): array
    {
        $paire = sodium_crypto_box_keypair();

        return [base64_encode(sodium_crypto_box_publickey($paire)), base64_encode($paire)];
    }

    public static function chiffrer(string $source, string $cible, string $clePublique): void
    {
        $publique = self::decoder($clePublique, SODIUM_CRYPTO_BOX_PUBLICKEYBYTES, 'clé publique');
        $cle = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        [$etat, $entete] = sodium_crypto_secretstream_xchacha20poly1305_init_push($cle);
        $scellee = sodium_crypto_box_seal($cle, $publique);

        $in = self::ouvrir($source, 'rb');
        $out = self::ouvrir($cible, 'wb');
        try {
            fwrite($out, self::MAGIC.pack('n', strlen($scellee)).$scellee.$entete);
            $bloc = fread($in, self::CHUNK);
            do {
                $suivant = feof($in) ? '' : fread($in, self::CHUNK);
                $final = $suivant === '' || $suivant === false;
                $chiffre = sodium_crypto_secretstream_xchacha20poly1305_push($etat, (string) $bloc, '',
                    $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                fwrite($out, pack('N', strlen($chiffre)).$chiffre);
                $bloc = $suivant;
            } while (! $final);
        } finally {
            fclose($in);
            fclose($out);
            sodium_memzero($cle);
        }
    }

    public static function dechiffrer(string $source, string $cible, string $clePaire): void
    {
        $paire = self::decoder($clePaire, SODIUM_CRYPTO_BOX_KEYPAIRBYTES, 'clé privée');
        $in = self::ouvrir($source, 'rb');
        $out = self::ouvrir($cible, 'wb');
        try {
            if (fread($in, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new RuntimeException("Ce fichier n'est pas une sauvegarde chiffrée.");
            }
            $longueur = unpack('n', (string) fread($in, 2))[1] ?? 0;
            $cle = sodium_crypto_box_seal_open((string) fread($in, $longueur), $paire);
            if ($cle === false) {
                throw new RuntimeException("Cette clé privée n'ouvre pas ce fichier (autre paire de clés ?).");
            }
            $etat = sodium_crypto_secretstream_xchacha20poly1305_init_pull(
                (string) fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $cle);
            $final = false;
            while (! $final) {
                $taille = fread($in, 4);
                if ($taille === false || strlen($taille) < 4) {
                    throw new RuntimeException('Sauvegarde incomplète : le fichier a été coupé.');
                }
                $resultat = sodium_crypto_secretstream_xchacha20poly1305_pull($etat, (string) fread($in, unpack('N', $taille)[1]));
                if ($resultat === false) {
                    throw new RuntimeException('Sauvegarde altérée : elle ne se déchiffre pas.');
                }
                [$clair, $tag] = $resultat;
                fwrite($out, $clair);
                $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($cible);
            throw $e instanceof RuntimeException ? $e : new RuntimeException('Sauvegarde illisible : '.$e->getMessage(), 0, $e);
        } finally {
            fclose($in);
            if (is_resource($out)) {
                fclose($out);
            }
        }
    }

    private static function decoder(string $valeur, int $taille, string $nom): string
    {
        $octets = base64_decode(trim($valeur), true);
        if ($octets === false || strlen($octets) !== $taille) {
            throw new RuntimeException("La {$nom} n'a pas le bon format.");
        }

        return $octets;
    }

    /** @return resource */
    private static function ouvrir(string $chemin, string $mode)
    {
        $f = @fopen($chemin, $mode);
        if (! $f) {
            throw new RuntimeException("Fichier inaccessible : {$chemin}");
        }

        return $f;
    }
}
