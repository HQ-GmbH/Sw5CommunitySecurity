<?php

declare(strict_types=1);

/*
 * This file is part of Sw5CommunitySecurity.
 *
 * (c) HQ GmbH <https://www.hqgmbh.de>
 *
 * Licensed under the GNU General Public License v3.0.
 * See the LICENSE file distributed with this source code.
 */

namespace Sw5CommunitySecurity\Tests\Unit\Components\PageCache;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sw5CommunitySecurity\Components\PageCache\PersonalResponse;

final class PersonalResponseTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function variables(): iterable
    {
        yield 'nothing assigned' => [[], false];
        yield 'listing page' => [['sArticles' => [['articleID' => 1]], 'sCategoryContent' => ['id' => 3]], false];
        yield 'checkout info of a new guest' => [['userInfo' => null, 'sBasketQuantity' => 0, 'sBasketAmount' => 0, 'sNotesQuantity' => 0, 'sUserLoggedIn' => false], false];
        yield 'greeting' => [['userInfo' => ['firstname' => 'Erika', 'lastname' => 'Beispiel']], true];
        yield 'basket count' => [['sBasketQuantity' => 2], true];
        yield 'notepad count' => [['sNotesQuantity' => 1], true];
        yield 'empty comparison' => [['sComparisons' => []], false];
        yield 'comparison' => [['sComparisons' => [['articleID' => 5]]], true];
        yield 'notification variants' => [['ShowNotification' => true, 'NotificationVariants' => ['SW10001']], true];
        yield 'notification without variants' => [['ShowNotification' => true, 'NotificationVariants' => [], 'WaitingForOptInApprovement' => null], false];
        yield 'notification waiting for opt-in' => [['WaitingForOptInApprovement' => true], true];
        yield 'blog comment form prefilled' => [['sFormData' => ['eMail' => 'erika@example.org', 'name' => 'Erika Beispiel']], true];
        yield 'review form prefilled' => [['sFormData' => ['sVoteMail' => 'erika@example.org', 'sVoteName' => 'Erika Beispiel']], true];
        yield 'nested form data' => [['sFormData' => ['address' => ['city' => 'Musterstadt']]], true];
        yield 'empty form data' => [['sFormData' => ['eMail' => '', 'name' => ' ']], false];
        yield 'form data not an array' => [['sFormData' => 'x'], false];
    }

    /**
     * @param array<string, mixed> $variables
     */
    #[DataProvider('variables')]
    public function testShowsPersonalData(array $variables, bool $expected): void
    {
        static::assertSame($expected, PersonalResponse::showsPersonalData($variables));
    }

    public function testContextCookieOfTheAnswerMustMatchTheRequest(): void
    {
        $set = static fn (?string $value): array => [['name' => 'nocache', 'value' => 'x'], ['name' => PersonalResponse::CONTEXT_COOKIE, 'value' => $value]];

        // guest: Shopware resets the cookie (value null), the request has none
        static::assertFalse(PersonalResponse::hasOutdatedContext(null, $set(null)));
        // customer with matching cookie
        static::assertFalse(PersonalResponse::hasOutdatedContext('abc', $set('abc')));
        // answer sets a key, the request has none
        static::assertTrue(PersonalResponse::hasOutdatedContext(null, $set('abc')));
        // answer resets or changes the key of the request
        static::assertTrue(PersonalResponse::hasOutdatedContext('abc', $set(null)));
        static::assertTrue(PersonalResponse::hasOutdatedContext('abc', $set('def')));
        // the answer does not touch the cookie
        static::assertFalse(PersonalResponse::hasOutdatedContext('abc', [['name' => 'nocache', 'value' => 'x'], 'garbage']));
    }

    public function testIsFilledBehavesLikeNotEmpty(): void
    {
        foreach ([null, false, 0, 0.0, '', '0', []] as $value) {
            static::assertFalse(PersonalResponse::isFilled($value));
        }
        foreach ([true, 1, 2.5, 'EK', ' ', ['x'], 'false'] as $value) {
            static::assertTrue(PersonalResponse::isFilled($value));
        }
    }

    public function testOwnTaxRules(): void
    {
        static::assertFalse(PersonalResponse::hasOwnTaxRules('{"1":{"tax":19}}', '{"1":{"tax":19}}'));
        static::assertTrue(PersonalResponse::hasOwnTaxRules('{"1":{"tax":20}}', '{"1":{"tax":19}}'));
    }
}
