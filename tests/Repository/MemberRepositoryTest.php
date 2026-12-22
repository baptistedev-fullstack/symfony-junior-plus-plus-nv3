<?php

namespace App\Tests\Repository;

use App\DataFixtures\AppFixtures;
use App\Entity\Member;
use App\Repository\MemberRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\InMemoryUser;

class MemberRepositoryTest extends KernelTestCase
{
    private MemberRepository $members;

    protected function setUp(): void
    {
        self::bootKernel();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($entityManager);
        $entityManager->clear();
        $this->members = static::getContainer()->get(MemberRepository::class);
    }

    public function testUpgradePasswordWritesTheNewHashOfThatMemberOnly(): void
    {
        $alice = $this->members->findOneBy(['email' => 'alice@example.com']);
        $this->assertInstanceOf(Member::class, $alice);
        $bobBefore = $this->storedHash('bob@example.com');

        $this->members->upgradePassword($alice, 'nouveau-hash');

        $this->assertSame('nouveau-hash', $this->storedHash('alice@example.com'));
        $this->assertSame($bobBefore, $this->storedHash('bob@example.com'));
    }

    public function testUpgradePasswordRefusesAUserThatIsNotAMember(): void
    {
        $this->expectException(UnsupportedUserException::class);

        $this->members->upgradePassword(new InMemoryUser('alice@example.com', 'x'), 'nouveau-hash');
    }

    private function storedHash(string $email): string
    {
        return (string) static::getContainer()->get(Connection::class)->fetchOne('SELECT password FROM member WHERE email = ?', [$email]);
    }
}
