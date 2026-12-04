<?php

namespace App\Tests\Controller;

use App\Entity\GuildInformation;
use App\Entity\Point;
use App\Tests\ApiTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class PointCsvImportTest extends ApiTestCase
{
    private function guild(string $id, string $name): void
    {
        $this->em->persist((new GuildInformation())->setGuildId($id)->setName($name)->setSlug($id));
        $this->em->flush();
    }

    private function upload(string $content, ?string $guildId = null, string $filename = 'points.csv'): void
    {
        $crawler = $this->client->request('GET', '/admin/points/import');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="form[_token]"]')->attr('value');
        $path = tempnam(sys_get_temp_dir(), 'point-import-');
        file_put_contents($path, $content);
        $form = ['_token' => $token];
        if ($guildId !== null) {
            $form['guild'] = $guildId;
        }
        try {
            $this->client->request('POST', '/admin/points/import', ['form' => $form], [
                'form' => ['file' => new UploadedFile($path, $filename, 'text/csv', null, true)],
            ]);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function pointCount(): int
    {
        $this->em->clear();
        return $this->em->getRepository(Point::class)->count([]);
    }

    public function testAccessAndTemplate(): void
    {
        $this->client->request('GET', '/admin/points/import');
        self::assertResponseStatusCodeSame(401);

        $user = $this->createUser('user@example.test', ['ROLE_USER'], []);
        $this->client->loginUser($user);
        $this->client->request('GET', '/admin/points/import/template');
        self::assertResponseStatusCodeSame(403);

        $admin = $this->createUser('admin@example.test', ['ROLE_GUILD_HANDLER'], [self::GUILD_A]);
        $this->client->loginUser($admin);
        $this->client->request('GET', '/admin/points/import/template');
        self::assertResponseIsSuccessful();
        self::assertSame("nom;prénom;points;email;raison\r\n", $this->client->getResponse()->getContent());
    }

    public function testImportsUsingEmailThenNameAndAllowsQuotedFields(): void
    {
        $this->guild(self::GUILD_A, 'Association A');
        $admin = $this->createUser('admin@example.test', ['ROLE_GUILD_HANDLER']);
        $first = $this->createUser('first@example.test', ['ROLE_USER'], []);
        $first->setNom('Dupont')->setPrenom('Alice');
        $second = $this->createUser('second@example.test', ['ROLE_USER'], []);
        $second->setNom('Martin')->setPrenom('Bob');
        $this->em->flush();
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/admin/points/import');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('select[name="form[guild]"]'));
        self::assertSelectorTextContains('body', 'Association A');

        $this->upload("\xEF\xBB\xBFnom;prénom;points;email;raison\r\nAutre;Nom;1,5;FIRST@example.test;\"Bravo; merci\"\r\nMartin;Bob;-2;inconnu@example.test;\"Deux\nlignes\"\r\nMartin;Bob;3;;\r\n");
        self::assertResponseRedirects('/admin/points/import');
        self::assertSame(3, $this->pointCount());
        $points = $this->em->getRepository(Point::class)->findBy([], ['id' => 'ASC']);
        self::assertSame('first@example.test', $points[0]->getUser()->getEmail());
        self::assertSame(1.5, $points[0]->getPoints());
        self::assertSame('Bravo; merci', $points[0]->getReason());
        self::assertSame('second@example.test', $points[1]->getUser()->getEmail());
        self::assertSame("Deux\nlignes", $points[1]->getReason());
        self::assertSame('Aucune raison fournie', $points[2]->getReason());
        self::assertSame(self::GUILD_A, $points[2]->getGuildId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', '3 attribution(s) de points importée(s)');
    }

    public function testErrorsAreAtomicAndAmbiguousNamesAreRejected(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_GUILD_HANDLER']);
        $this->createUser('first@example.test', ['ROLE_USER'], []);
        $this->createUser('second@example.test', ['ROLE_USER'], []);
        $this->client->loginUser($admin);

        $this->upload("nom;prénom;points;email;raison\nX;Y;1;first@example.test;ok\nNom;Prenom;1;;\nAbsent;Eleve;2;;\n");
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ligne 3 : plusieurs utilisateurs');
        self::assertSelectorTextContains('body', 'Ligne 4 : utilisateur introuvable');
        self::assertSame(0, $this->pointCount());
    }

    public function testMultipleGuildsAndForgedGuildAreRejected(): void
    {
        $this->guild(self::GUILD_A, 'Association A');
        $this->guild(self::GUILD_B, 'Association B');
        $admin = $this->createUser('admin@example.test', ['ROLE_GUILD_HANDLER'], [self::GUILD_A, self::GUILD_B]);
        $this->createUser('first@example.test', ['ROLE_USER'], []);
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/points/import');
        self::assertCount(1, $crawler->filter('select[name="form[guild]"]'));

        $csv = "nom;prénom;points;email;raison\n;;;first@example.test;ok\n";
        $this->upload($csv, 'foreign');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'guilde sélectionnée n’est pas autorisée');
        self::assertSame(0, $this->pointCount());
        $this->upload($csv);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->pointCount());
        $this->upload("nom;prénom;points;email;raison\n;;1;first@example.test;ok\n", self::GUILD_B);
        self::assertResponseRedirects('/admin/points/import');
        $this->em->clear();
        self::assertSame(self::GUILD_B, $this->em->getRepository(Point::class)->findOneBy([])->getGuildId());
    }

    public function testInvalidFilesAndRowsAreRejected(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_GUILD_HANDLER']);
        $this->createUser('first@example.test', ['ROLE_USER'], []);
        $this->client->loginUser($admin);
        foreach ([
            ["nom,prénom,points,email,raison\n", 'en-tête'],
            ["nom;prénom;points;email;raison\n;;non;first@example.test;ok\n", 'points invalide'],
            ["nom;prénom;points;email;raison\n;;1;first@example.test\n", 'cinq colonnes'],
            ["nom;prénom;points;email;raison\n", 'aucune ligne de données'],
            ["nom;prénom;points;email;raison\n;;1;first@example.test;\xFF\n", 'UTF-8'],
            ["nom;prénom;points;email;raison\n;;1;first@example.test;\"inachevé", 'guillemet non fermé'],
            ["nom;prénom;points;email;raison\n;;1;first@example.test;\"ok\"oops\n", 'format CSV invalide'],
            ["nom;prénom;points;email;raison\n;;1;first@example.test;ok\n", 'fichier CSV valide', 'points.txt'],
            ["nom;prénom;points;email;raison\n".str_repeat(";;1;first@example.test;ok\n", 501), '500 lignes'],
            ["nom;prénom;points;email;raison\n;;1;first@example.test;".str_repeat('a', 1000001), 'dépasser 1 Mo'],
        ] as $case) {
            $this->upload($case[0], null, $case[2] ?? 'points.csv');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $case[1]);
            self::assertSame(0, $this->pointCount());
        }
    }

    public function testNoGuildCannotImport(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_GUILD_HANDLER'], []);
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/points/import');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Vous ne gérez aucune guilde');
        self::assertCount(0, $crawler->filter('input[type="file"]'));
    }

    public function testCsrfTokenIsRequired(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_GUILD_HANDLER']);
        $this->createUser('first@example.test', ['ROLE_USER'], []);
        $this->client->loginUser($admin);
        $path = tempnam(sys_get_temp_dir(), 'point-import-');
        file_put_contents($path, "nom;prénom;points;email;raison\n;;1;first@example.test;ok\n");
        try {
            $this->client->request('POST', '/admin/points/import', ['form' => ['_token' => 'invalid']], [
                'form' => ['file' => new UploadedFile($path, 'points.csv', 'text/csv', null, true)],
            ]);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->pointCount());
    }
}
