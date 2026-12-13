<?php

declare(strict_types=1);

namespace OutputDataConfigToolkitBundle\Tests\Unit\Controller;

use Codeception\Test\Unit;
use OutputDataConfigToolkitBundle\Controller\ClassController;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\FactoryInterface;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class ClassControllerAuthorizationTest extends Unit
{
    public function testUserWithoutBundlePermissionIsDenied(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isAllowed')->willReturn(false);

        $this->expectException(AccessDeniedHttpException::class);
        $this->buildController($user)->getClassDefinitionForColumnConfigAction(
            new Request(['id' => 'PROD', 'oid' => 601, 'target_oid' => 601]),
            new EventDispatcher(),
            $this->createMock(FactoryInterface::class)
        );
    }

    public function testUserWithoutViewOnTargetObjectIsDenied(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isAllowed')->willReturn(true);

        $target = $this->createPartialMock(Folder::class, ['isAllowed', 'getId']);
        $target->method('isAllowed')->willReturn(false);
        $target->method('getId')->willReturn(602);
        RuntimeCache::set('object_602', $target);

        $this->expectException(AccessDeniedHttpException::class);
        $this->buildController($user)->getClassDefinitionForColumnConfigAction(
            new Request(['id' => 'PROD', 'oid' => 602, 'target_oid' => 602]),
            new EventDispatcher(),
            $this->createMock(FactoryInterface::class)
        );
    }

    private function buildController(User $user): ClassController
    {
        return new class($user) extends ClassController {
            public function __construct(private User $testUser)
            {
            }

            protected function getPimcoreUser(): ?User
            {
                return $this->testUser;
            }

            protected function jsonResponse(mixed $data, int $status = 200, array $headers = [], bool $json = false): JsonResponse
            {
                return new JsonResponse($data, $status);
            }
        };
    }
}
