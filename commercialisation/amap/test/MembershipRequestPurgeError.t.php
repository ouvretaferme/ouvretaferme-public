<?php
namespace amap;

require_once __DIR__.'/MembershipRequestFixture.t.php';
require_once __DIR__.'/../../pass/test/CronDatabaseFixture.php';

/**
 * L'effacement de nuit des demandes jamais confirmées (`MembershipRequestLib::purgeUnconfirmed()`), quand l'une ne
 * s'efface pas : elle se journalise avec son AMAP, les autres s'effacent, et elle s'efface au passage qui suit.
 *
 * MySQL lève lui-même l'erreur, une fois (`\pass\CronDatabaseFixture`).
 *
 * Lancement : dev/test package=amap file=MembershipRequestPurgeError
 */
class MembershipRequestPurgeErrorTest extends MembershipRequestFixtureTest {

	private \pass\CronDatabaseFixture $database;

	public function setUp(): void {

		$this->database = \pass\CronDatabaseFixture::install();

		parent::setUp();

	}

	public function tearDown(): void {

		try {
			parent::tearDown();
		} finally {
			\pass\CronDatabaseFixture::uninstall();
		}

	}

	public function testARequestInErrorLeavesTheOthersErased(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		foreach(['zztest.purge1@example.org', 'zztest.purge2@example.org'] as $email) {
			$this->executePage($this->pathCreate(), $this->input(['email' => $email]));
		}

		$cMembershipRequest = $this->unconfirmed($eStructure);

		$this->assertEquals(2, $cMembershipRequest->count(), 'témoin : les deux demandes ne sont pas reçues');

		$this->setClock(date('Y-m-d H:i:s', strtotime($cMembershipRequest->last()['createdAt'].' +8 days')));

		// La première des deux : la base porte aussi les demandes d'autres AMAP.
		$eMembershipRequestFailed = $cMembershipRequest->first();

		$this->database->failIn(NULL, match: fn(string $query): bool => (preg_match('/^\s*DELETE\b.*'.MembershipRequest::model()->getTable().'\b.*\b'.$eMembershipRequestFailed['id'].'\b/is', $query) === 1));

		$warnings = $this->purge($eStructure, 1);

		$this->assertEquals(1, count($warnings), 'le journal ne porte pas une ligne pour l\'erreur : '.json_encode($warnings));
		$this->assertTrue(str_starts_with($warnings[0] ?? '', 'amap/cron/membership:expire: structure '.$eStructure['id'].', membership request '.$eMembershipRequestFailed['id'].': '), 'le journal ne nomme pas l\'AMAP de la demande');

		$this->assertEquals([], $this->purge($eStructure, 0), 'le passage qui suit l\'erreur se journalise encore');

	}

	/** Un passage, les demandes des autres AMAP de la base mises de côté, et ce qu'il journalise. */
	private function purge(\structure\Structure $eStructure, int $left): array {

		$warnings = [];

		set_error_handler(function(int $code, string $error) use(&$warnings) {
			$warnings[] = $error;
			return TRUE;
		});

		try {
			$this->database->run(fn() => MembershipRequestLib::purgeUnconfirmed());
		} finally {
			restore_error_handler();
		}

		$this->assertEquals($left, $this->unconfirmed($eStructure)->count(), 'il reste d\'autres demandes que celle en erreur');

		return $warnings;

	}

	private function unconfirmed(\structure\Structure $eStructure): \Collection {

		return MembershipRequest::model()
			->select(['id', 'createdAt'])
			->whereAmap($eStructure)
			->whereConfirmedAt(NULL)
			->whereEmail('LIKE', 'zztest.purge%')
			->sort('id')
			->getCollection();

	}

}
?>
