<?php
namespace quotation;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Un geste fait depuis la page d'une collecte restée ouverte, alors que le réseau l'a terminée, demandée ou envoyée
 * entre-temps : le panneau comme l'écriture disent pourquoi le geste n'a plus lieu, et rien ne s'écrit.
 *
 * Décor : `CommunityDecorTest`. Ce que chaque méthode écrit vit dans sa transaction, annulée à la fin.
 *
 * Lancement : dev/test package=quotation file=CollectStale
 */
class CollectStaleTest extends CommunityDecorTest {

	use \structure\PageReplayFixture;

	private function getCollect(bool $requested): Collect {
		return $this->seedCollect(date('Y-m-d', \Clock::shift('+3 days')), $requested, 'zzTest collecte périmée');
	}

	private function replay(string $name, string $method, Collect $eCollect, array $input = []): \Throwable {

		return $this->replayPage('quotation/community', $name, $method, $this->eUserAdmin, $input + [
			'id' => (string)$this->eStructureNetwork['id'],
			'collect' => (string)$eCollect['id'],
		]);

	}

	private function getRow(Collect $eCollect): array {

		$eCollectRead = Collect::model()
			->select(['name', 'endsAt', 'closedAt', 'requestedAt', 'reportedAt', 'word'])
			->whereId($eCollect)
			->get();

		return $eCollectRead->getArrayCopy();

	}

	private function countMails(Collect $eCollect): int {
		return CommunityMail::model()->whereCollect($eCollect)->count();
	}

	/** Le refus porte ce nom, sans qu'une ligne de la collecte ni un e-mail ne s'écrive. */
	private function assertStale(string $fail, string $name, string $method, Collect $eCollect, array $input = []): void {

		$row = $this->getRow($eCollect);
		$mails = $this->countMails($eCollect);
		$invitations = InvitationLib::getByCommunity($this->eStructureNetwork)->count();

		$thrown = $this->replay($name, $method, $eCollect, $input);

		$this->assertEquals([$fail], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown), $name.' dit pourquoi');
		$this->assertEquals($row, $this->getRow($eCollect), $name.' laisse la collecte telle quelle');
		$this->assertEquals([$mails, $invitations], [$this->countMails($eCollect), InvitationLib::getByCommunity($this->eStructureNetwork)->count()], $name.' n\'écrit à personne');

	}

	/** Les panneaux d'une collecte en cours s'ouvrent, puis disent tous qu'elle est terminée. */
	public function testClosedMeanwhile(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eCollect = $this->getCollect(TRUE);
		$eCollectWaiting = $this->getCollect(FALSE);

		$panels = [
			['remindCollect', $eCollect, 'Collect::remindClosed'],
			['inviteCollect', $eCollect, 'Collect::closedAlready'],
			['updateCollect', $eCollect, 'Collect::closedAlready'],
			['closeCollect', $eCollect, 'Collect::closedAlready'],
			['requestCollect', $eCollectWaiting, 'Collect::closedAlready'],
		];

		foreach($panels as [$name, $eCollectPanel]) {
			$thrown = $this->replay($name, 'GET', $eCollectPanel);
			$this->assertEquals(\ViewAction::class, get_class($thrown), $name.' s\'ouvre sur une collecte en cours : '.$this->describeThrown($thrown));
		}

		CollectLib::close($eCollect);
		CollectLib::close($eCollectWaiting);

		foreach($panels as [$name, $eCollectPanel, $fail]) {
			$this->assertStale($fail, $name, 'GET', $eCollectPanel);
		}

		$this->assertStale('Collect::remindClosed', 'doRemind', 'POST', $eCollect);
		$this->assertStale('Collect::closedAlready', 'doInvite', 'POST', $eCollect, ['emails' => 'zztest.perimee@example.org']);
		$this->assertStale('Collect::closedAlready', 'doUpdateCollect', 'POST', $eCollect, ['name' => 'zzTest autre nom', 'endsAt' => date('Y-m-d', \Clock::shift('+5 days'))]);
		$this->assertStale('Collect::closedAlready', 'doCloseCollect', 'POST', $eCollect);
		$this->assertStale('Collect::closedAlready', 'doRequestCollect', 'POST', $eCollectWaiting);

	}

	/** La demande est partie d'un autre onglet : le refus le dit, et non que la collecte serait terminée. */
	public function testRequestedMeanwhile(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eCollect = $this->getCollect(TRUE);

		$this->assertStale('Collect::requested', 'requestCollect', 'GET', $eCollect);
		$this->assertStale('Collect::requested', 'doRequestCollect', 'POST', $eCollect);

	}

	/** Le mot du réseau, une fois le relevé envoyé. */
	public function testReportedMeanwhile(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eCollect = $this->getCollect(TRUE);

		CollectLib::close($eCollect);

		$thrown = $this->replay('updateWord', 'GET', $eCollect);
		$this->assertEquals(\NotExpectedAction::class, get_class($thrown), 'un relevé sans prix n\'est pas dit envoyé : '.$this->describeThrown($thrown));

		Collect::model()->update($eCollect, ['reportedAt' => \Clock::datetime()]);

		$this->assertStale('Collect::wordSent', 'updateWord', 'GET', $eCollect);
		$this->assertStale('Collect::wordSent', 'doUpdateWord', 'POST', $eCollect, ['word' => 'Merci à toutes les fermes']);

	}

}
?>
