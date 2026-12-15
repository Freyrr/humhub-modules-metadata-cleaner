<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner\functional;

use metadataCleaner\FunctionalTester;

/**
 * The settings, log and cleaning job are for system administrators only.
 */
class AdminAccessCest
{
    public function testAdminCanOpenTheSettings(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/metadata-cleaner/admin');
        $I->seeResponseCodeIs(200);
        $I->see('Existing files');
    }

    /**
     * The copyright setting is shown ticked by default, with its note, and can be switched off.
     */
    public function testCopyrightSettingIsOnByDefaultAndCanBeSwitchedOff(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/metadata-cleaner/admin');
        $I->see('Keep the copyright information (author, copyright notice, credit, usage terms)');
        $I->see('the author name can be personal data');
        $I->seeCheckboxIsChecked('#configureform-keepcopyright');

        $I->uncheckOption('#configureform-keepcopyright');
        $I->click('Save');
        $I->seeResponseCodeIs(200);
        $I->amOnRoute('/metadata-cleaner/admin');
        $I->dontSeeCheckboxIsChecked('#configureform-keepcopyright');
        if (\Yii::$app->getModule('metadata-cleaner')->getKeepCopyright()) {
            throw new \RuntimeException('The setting was not saved.');
        }

        $I->checkOption('#configureform-keepcopyright');
        $I->click('Save');
        $I->amOnRoute('/metadata-cleaner/admin');
        $I->seeCheckboxIsChecked('#configureform-keepcopyright');
    }

    public function testUserCannotOpenTheSettings(FunctionalTester $I): void
    {
        $I->amUser2();
        $I->amOnRoute('/metadata-cleaner/admin');
        $I->seeResponseCodeIs(403);
    }

    public function testUserCannotStartTheCleaningJob(FunctionalTester $I): void
    {
        $I->amUser2();
        $I->sendAjaxPostRequest('/index-test.php?r=metadata-cleaner/admin/bulk-clean', ['op' => 'start']);
        $I->seeResponseCodeIs(403);
    }
}
