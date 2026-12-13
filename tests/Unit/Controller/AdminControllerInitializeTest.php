<?php

declare(strict_types=1);

namespace OutputDataConfigToolkitBundle\Tests\Unit\Controller;

use Codeception\Test\Unit;
use OutputDataConfigToolkitBundle\Controller\AdminController;
use OutputDataConfigToolkitBundle\Event\InitializeEvent;
use OutputDataConfigToolkitBundle\Event\OutputDataConfigToolkitEvents;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AdminControllerInitializeTest extends Unit
{
    public function testObjectReplacedByListenerIsAuthorizedBeforeItIsReturned(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isAllowed')->willReturn(true);

        $requested = $this->createPartialMock(Folder::class, ['isAllowed', 'getId']);
        $requested->method('isAllowed')->willReturn(true);
        $requested->method('getId')->willReturn(501);

        $replacement = $this->createPartialMock(Folder::class, ['isAllowed', 'getId']);
        $replacement->method('isAllowed')->willReturn(false);
        $replacement->method('getId')->willReturn(502);

        RuntimeCache::set('object_501', $requested);
        RuntimeCache::set('object_502', $replacement);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            OutputDataConfigToolkitEvents::INITIALIZE,
            static function (InitializeEvent $event) use ($replacement): void {
                $event->setObject($replacement);
            }
        );

        $controller = new class($this->createMock(TranslatorInterface::class), $user) extends AdminController {
            public function __construct(TranslatorInterface $translator, private User $testUser)
            {
                parent::__construct($translator);
            }

            protected function getPimcoreUser(): ?User
            {
                return $this->testUser;
            }

            protected function jsonResponse(mixed $data, int $status = 200, array $headers = [], bool $json = false): \Symfony\Component\HttpFoundation\JsonResponse
            {
                return new \Symfony\Component\HttpFoundation\JsonResponse($data, $status);
            }
        };

        $this->expectException(AccessDeniedHttpException::class);
        $controller->initializeAction(new Request(['id' => 501]), $dispatcher);
    }
}
