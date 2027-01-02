<?php

namespace Tests\Feature;

use App\Services\SauvegardeChiffree;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Tests\TestCase;

class SauvegardeChiffreeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sauvegarde-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function chemin(string $nom): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.$nom;
    }

    public function test_only_the_private_key_gives_the_backup_back(): void
    {
        [$publique, $paire] = SauvegardeChiffree::genererCles();
        foreach (['vide' => '', 'petit' => 'INSERT INTO t VALUES (1);', 'gros' => random_bytes(2 * 1048576 + 123), 'pile' => random_bytes(1048576)] as $nom => $contenu) {
            file_put_contents($this->chemin("$nom.sql.gz"), $contenu);
            SauvegardeChiffree::chiffrer($this->chemin("$nom.sql.gz"), $this->chemin("$nom.enc"), $publique);
            $this->assertStringStartsWith(SauvegardeChiffree::MAGIC, file_get_contents($this->chemin("$nom.enc")));
            if ($contenu !== '') {
                $this->assertStringNotContainsString(substr($contenu, 0, 20), file_get_contents($this->chemin("$nom.enc")));
            }

            SauvegardeChiffree::dechiffrer($this->chemin("$nom.enc"), $this->chemin("$nom.out"), $paire);
            $this->assertSame($contenu, file_get_contents($this->chemin("$nom.out")), $nom);
        }

        // Another key pair doesn't open it, and leaves nothing behind.
        [, $autre] = SauvegardeChiffree::genererCles();
        $this->assertRefus(fn () => SauvegardeChiffree::dechiffrer($this->chemin('petit.enc'), $this->chemin('x.out'), $autre), "n'ouvre pas");
        $this->assertFileDoesNotExist($this->chemin('x.out'));
    }

    public function test_a_file_cut_short_or_altered_is_refused(): void
    {
        [$publique, $paire] = SauvegardeChiffree::genererCles();
        file_put_contents($this->chemin('a.sql.gz'), random_bytes(1048576 + 50));
        SauvegardeChiffree::chiffrer($this->chemin('a.sql.gz'), $this->chemin('a.enc'), $publique);
        $chiffre = file_get_contents($this->chemin('a.enc'));

        file_put_contents($this->chemin('coupe.enc'), substr($chiffre, 0, -60));
        $this->assertRefus(fn () => SauvegardeChiffree::dechiffrer($this->chemin('coupe.enc'), $this->chemin('c.out'), $paire), '');

        $altere = $chiffre;
        $altere[200] = $altere[200] === 'A' ? 'B' : 'A';
        file_put_contents($this->chemin('altere.enc'), $altere);
        $this->assertRefus(fn () => SauvegardeChiffree::dechiffrer($this->chemin('altere.enc'), $this->chemin('d.out'), $paire), 'altérée');
        $this->assertFileDoesNotExist($this->chemin('d.out'));

        file_put_contents($this->chemin('clair.enc'), 'pas chiffré');
        $this->assertRefus(fn () => SauvegardeChiffree::dechiffrer($this->chemin('clair.enc'), $this->chemin('e.out'), $paire), "n'est pas");
    }

    public function test_the_key_commands_make_the_pair_once_and_decrypt(): void
    {
        $cle = $this->chemin('cle-privee.key');
        $this->assertSame(0, Artisan::call('db:cles-sauvegarde', ['fichier' => $cle]));
        $this->assertSame(1, preg_match('/BACKUP_PUBLIC_KEY=(\S+)/', Artisan::output(), $m));

        // A second pair would orphan the backups made with the first.
        $this->assertSame(1, Artisan::call('db:cles-sauvegarde', ['fichier' => $cle]));

        file_put_contents($this->chemin('b.sql.gz'), 'dump');
        SauvegardeChiffree::chiffrer($this->chemin('b.sql.gz'), $this->chemin('b.sql.gz.enc'), $m[1]);
        unlink($this->chemin('b.sql.gz'));
        $this->assertSame(0, Artisan::call('db:dechiffrer', ['fichier' => $this->chemin('b.sql.gz.enc'), '--cle' => $cle]));
        $this->assertSame('dump', file_get_contents($this->chemin('b.sql.gz')));

        // It never writes over a file.
        $this->assertSame(1, Artisan::call('db:dechiffrer', ['fichier' => $this->chemin('b.sql.gz.enc'), '--cle' => $cle]));
    }

    private function assertRefus(callable $f, string $message): void
    {
        try {
            $f();
            $this->fail('Refus attendu');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }
}
