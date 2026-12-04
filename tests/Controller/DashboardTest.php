<?php

namespace App\Tests\Controller;

use App\Entity\Date;
use App\Entity\GuildInformation;
use App\Tests\ApiTestCase;

final class DashboardTest extends ApiTestCase
{
    public function testDashboardShowsOnlyManagedGuildsAndTheirActivity(): void
    {
        $this->em->persist((new GuildInformation())->setGuildId(self::GUILD_A)->setName('Association A')->setSlug('association-a'));
        $this->em->persist((new GuildInformation())->setGuildId(self::GUILD_B)->setName('Association B')->setSlug('association-b'));
        $admin = $this->createUser('handler@example.test', ['ROLE_GUILD_HANDLER'], [self::GUILD_A, 'unknown']);
        $student = $this->createUser('student@example.test', ['ROLE_USER'], []);
        $student->setNom('Visible')->setPrenom('Alice');
        $other = $this->createUser('other@example.test', ['ROLE_USER'], []);
        $other->setNom('Secret')->setPrenom('Bob');
        $this->createPoint($student, self::GUILD_A, 3.5)->setReason('Visible reason');
        $this->createPoint($student, self::GUILD_A, -1.0);
        $this->createPoint($other, self::GUILD_B, 99.0)->setReason('Secret reason');
        $future = (new \DateTime())->modify('+10 days');
        $past = (new \DateTime())->modify('-10 days');
        foreach ([
            ['Session visible', $future, self::GUILD_A],
            ['Session secrète', $future, self::GUILD_B],
            ['Session passée', $past, self::GUILD_A],
        ] as [$title, $date, $guildId]) {
            $session = (new Date())->setTitle($title)->setDescription('test')->setDateDebut($date)->setDistanciel(false);
            $session->setGuildId($guildId);
            $this->em->persist($session);
        }
        $this->em->flush();
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#guilds-heading', 'Vos guildes');
        $cards = $crawler->filter('#guilds-heading + .row .card');
        self::assertCount(2, $cards);
        self::assertStringContainsString('Association A', $cards->eq(0)->text());
        self::assertStringContainsString('2,5', $cards->eq(0)->text());
        self::assertSame(['2,5', '1', '2'], $cards->eq(0)->filter('dd')->each(static fn ($node) => $node->text()));
        self::assertStringContainsString('Guilde inconnue', $cards->eq(1)->text());
        self::assertSelectorTextContains('body', 'Alice Visible');
        self::assertSelectorTextContains('body', 'Visible reason');
        self::assertSelectorTextContains('body', 'Session visible');
        self::assertSelectorTextNotContains('body', 'Association B');
        self::assertSelectorTextNotContains('body', 'Secret reason');
        self::assertSelectorTextNotContains('body', 'Bob Secret');
        self::assertSelectorTextNotContains('body', 'Session secrète');
        self::assertSelectorTextNotContains('body', 'Session passée');

        foreach (['/admin/points/import', '/admin/point-crud-v2', '/admin/point-crud-v2/new'] as $url) {
            self::assertCount(1, $crawler->filter('a[href="'.$url.'"]')->reduce(static fn ($link) => $link->ancestors()->filter('section[aria-labelledby="actions-heading"]')->count() > 0));
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
        }
    }

    public function testEmptyAndUnassignedGuildStates(): void
    {
        $user = $this->createUser('handler@example.test', ['ROLE_GUILD_HANDLER'], [self::GUILD_A, self::GUILD_B]);
        $this->client->loginUser($user);
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Aucune attribution de points pour vos guildes.');
        self::assertSelectorTextContains('body', 'Aucune session à venir pour vos guildes.');

        $user->setGuildIds([]);
        $this->em->flush();
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Vous ne gérez aucune guilde.');
        self::assertSelectorNotExists('section[aria-labelledby="actions-heading"]');
    }

    public function testUnauthorisedUserCannotAccessDashboard(): void
    {
        $this->client->loginUser($this->createUser('user@example.test', ['ROLE_USER'], []));
        $this->client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(403);
    }

    public function testRecentActivityAndSessionsAreLimitedAndOrdered(): void
    {
        $admin = $this->createUser('handler@example.test', ['ROLE_GUILD_HANDLER'], [self::GUILD_A]);
        $student = $this->createUser('student@example.test', ['ROLE_USER'], []);
        for ($i = 0; $i < 12; ++$i) {
            $this->createPoint($student, self::GUILD_A, 0.00001)
                ->setDate((new \DateTime())->modify(sprintf('-%d days', $i)))
                ->setReason('Attribution '.$i);
        }
        for ($i = 1; $i <= 7; ++$i) {
            $session = (new Date())->setTitle('Session '.$i)->setDescription('test')
                ->setDateDebut((new \DateTime())->modify(sprintf('+%d days', $i)))->setDistanciel(false);
            $session->setGuildId(self::GUILD_A);
            $this->em->persist($session);
        }
        $this->em->flush();
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertCount(10, $crawler->filter('section[aria-labelledby="recent-heading"] tbody tr'));
        self::assertStringContainsString('Attribution 0', $crawler->filter('section[aria-labelledby="recent-heading"] tbody tr')->first()->text());
        self::assertSelectorTextNotContains('body', 'Attribution 10');
        self::assertSelectorTextContains('body', '0,00001');
        self::assertCount(5, $crawler->filter('section[aria-labelledby="dates-heading"] li'));
        self::assertStringContainsString('Session 1', $crawler->filter('section[aria-labelledby="dates-heading"] li')->first()->text());
        self::assertSelectorTextNotContains('body', 'Session 6');
    }
}
