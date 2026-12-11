<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Infrastructure\Security\UnknownUserTimingSubscriber;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\EventListener\CheckCredentialsListener;
use Symfony\Component\Security\Http\EventListener\LoginThrottlingListener;
use Symfony\Component\Security\Http\EventListener\UserCheckerListener;

/**
 * Cablage reel du pare-feu : le hachage factice (oracle temporel) doit s'executer APRES le limiteur de
 * connexion mais AVANT le listener qui leve UserNotFoundException (sinon il n'est jamais atteint).
 */
final class LoginPipelineWiringTest extends KernelTestCase
{
    public function testDummyHashRunsBetweenTheThrottlerAndTheUserNotFoundFailure(): void
    {
        self::bootKernel();
        $dispatcher = self::getContainer()->get('security.event_dispatcher.main');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $order = [];
        foreach ($dispatcher->getListeners(CheckPassportEvent::class) as $listener) {
            $object = \is_array($listener) ? $listener[0] : null;
            if (\is_object($object)) {
                $order[] = $object::class;
            }
        }

        $mine = array_search(UnknownUserTimingSubscriber::class, $order, true);
        self::assertIsInt($mine, 'UnknownUserTimingSubscriber n\'est pas branche sur CheckPassportEvent.');
        self::assertGreaterThan(array_search(LoginThrottlingListener::class, $order, true), $mine, 'Doit passer apres le limiteur.');
        self::assertLessThan(array_search(UserCheckerListener::class, $order, true), $mine, 'Doit passer AVANT la levee de UserNotFoundException.');
        self::assertLessThan(array_search(CheckCredentialsListener::class, $order, true), $mine);
    }
}
