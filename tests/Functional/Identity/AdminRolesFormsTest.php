<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Entity\InstancePermission;
use App\Identity\Entity\InstanceRole;
use App\Identity\Entity\User;
use App\Tests\Support\DatabaseWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Admin role directory, permission matrix, add-user form and the permission catalog filter.
 */
final class AdminRolesFormsTest extends DatabaseWebTestCase
{
    public function testRoleDirectoryFilterNarrowsTheList(): void
    {
        [$client, $admin] = $this->bootWithDemoUser('roles-filter@example.com');
        $admin->setRoles(['ROLE_ADMIN']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->persistRole($em, 'Auditors', 'auditors');
        $this->persistRole($em, 'Operators', 'operators');
        $em->flush();

        $this->login($client, $admin);
        $client->request(Request::METHOD_GET, '/admin/roles');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form input[name="q"]');
        self::assertStringContainsString('Auditors', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('Operators', (string) $client->getResponse()->getContent());

        $client->request(Request::METHOD_GET, '/admin/roles', ['q' => 'audit']);
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Auditors', $html);
        self::assertStringNotContainsString('Operators', $html);
    }

    public function testPermissionCatalogFilterNarrowsTheList(): void
    {
        [$client, $admin] = $this->bootWithDemoUser('perm-filter@example.com');
        $admin->setRoles(['ROLE_ADMIN']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $first = $em->getRepository(InstancePermission::class)->findOneBy([]);
        self::assertInstanceOf(InstancePermission::class, $first);

        $this->login($client, $admin);
        $client->request(Request::METHOD_GET, '/admin/permissions');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form input[name="q"]');

        $client->request(Request::METHOD_GET, '/admin/permissions', ['q' => $first->getKey()]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($first->getKey(), (string) $client->getResponse()->getContent());

        $client->request(Request::METHOD_GET, '/admin/permissions', ['q' => 'no-such-permission-key-xyz']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($first->getKey(), (string) $client->getResponse()->getContent());
    }

    public function testPermissionMatrixSavesTheTickedPermissions(): void
    {
        [$client, $admin] = $this->bootWithDemoUser('roles-matrix@example.com');
        $admin->setRoles(['ROLE_ADMIN']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $role = $this->persistRole($em, 'Matrix', 'matrix');
        $em->flush();
        $permissions = $em->getRepository(InstancePermission::class)->findBy([], ['id' => 'ASC'], 2);
        self::assertCount(2, $permissions);

        $this->login($client, $admin);
        $crawler = $client->request(Request::METHOD_GET, '/admin/roles/'.$role->getUuid().'/permissions');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/permissions"]')->form();
        $first = 'permission_'.$permissions[0]->getId();
        self::assertTrue($form->has($first));
        $box = $form[$first];
        self::assertInstanceOf(ChoiceFormField::class, $box);
        $box->tick();
        $client->submit($form);
        self::assertResponseRedirects('/admin/roles/'.$role->getUuid().'/permissions');

        $em->clear();
        $saved = $em->getRepository(InstanceRole::class)->find($role->getId());
        self::assertInstanceOf(InstanceRole::class, $saved);
        self::assertCount(1, $saved->getPermissions());
        self::assertTrue($saved->hasPermissionKey($permissions[0]->getKey()));

        $crawler = $client->request(Request::METHOD_GET, '/admin/roles/'.$role->getUuid().'/permissions');
        $form = $crawler->filter('form[action$="/permissions"]')->form();
        $box = $form[$first];
        self::assertInstanceOf(ChoiceFormField::class, $box);
        $box->untick();
        $client->submit($form);
        $em->clear();
        $saved = $em->getRepository(InstanceRole::class)->find($role->getId());
        self::assertInstanceOf(InstanceRole::class, $saved);
        self::assertCount(0, $saved->getPermissions());
    }

    public function testAddUserToRoleByEmail(): void
    {
        [$client, $admin] = $this->bootWithDemoUser('roles-users@example.com');
        $admin->setRoles(['ROLE_ADMIN']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $role = $this->persistRole($em, 'Members', 'members');
        $member = new User();
        $member->setEmail('role-member@example.com');
        $member->setDisplayName('Role Member');
        $member->setPassword($hasher->hashPassword($member, 'secret'));
        $em->persist($member);
        $em->flush();

        $this->login($client, $admin);
        $usersUrl = '/admin/roles/'.$role->getUuid().'/users';
        $crawler = $client->request(Request::METHOD_GET, $usersUrl);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/users/add"]')->form(['admin_role_user_add[email]' => 'missing@example.com']);
        $client->submit($form);
        self::assertResponseRedirects($usersUrl);
        $client->followRedirect();
        self::assertSelectorExists('.flash');

        $crawler = $client->request(Request::METHOD_GET, $usersUrl);
        $form = $crawler->filter('form[action$="/users/add"]')->form(['admin_role_user_add[email]' => ' Role-Member@Example.com ']);
        $client->submit($form);
        self::assertResponseRedirects($usersUrl);

        $em->clear();
        $reloaded = $em->getRepository(User::class)->findOneBy(['email' => 'role-member@example.com']);
        self::assertInstanceOf(User::class, $reloaded);
        self::assertCount(1, $reloaded->getInstanceRoles());

        $crawler = $client->request(Request::METHOD_GET, $usersUrl);
        $form = $crawler->filter('form[action$="/users/add"]')->form(['admin_role_user_add[email]' => 'role-member@example.com']);
        $client->submit($form);
        self::assertResponseRedirects($usersUrl);
        $client->followRedirect();
        self::assertSelectorExists('.flash');
    }

    public function testAddUserRejectsAnInvalidEmail(): void
    {
        [$client, $admin] = $this->bootWithDemoUser('roles-invalid@example.com');
        $admin->setRoles(['ROLE_ADMIN']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $role = $this->persistRole($em, 'Strict', 'strict');
        $em->flush();

        $this->login($client, $admin);
        $crawler = $client->request(Request::METHOD_GET, '/admin/roles/'.$role->getUuid().'/users');
        $form = $crawler->filter('form[action$="/users/add"]')->form(['admin_role_user_add[email]' => 'not-an-email']);
        $client->submit($form);
        self::assertResponseStatusCodeSame(403);
    }

    private function persistRole(EntityManagerInterface $em, string $name, string $code): InstanceRole
    {
        $role = new InstanceRole();
        $role->setName($name);
        $role->setCode($code);
        $em->persist($role);

        return $role;
    }
}
