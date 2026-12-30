<?php
namespace main;

/**
 * L'état d'un rang dans les listes de l'administration. Sur la carte du téléphone, l'état attendu ne s'écrit pas : la date le
 * remplace. De 768 à 991 px, il se lit en texte. Un état qui demande un regard garde sa pastille à toutes les largeurs.
 *
 * Lancement : dev/test package=main file=AdminListState
 */
class AdminListStateTest extends \Test {

	private \structure\Structure $eStructure;

	public function setUp(): void {
		$this->eStructure = new \structure\Structure(['id' => 161138, 'name' => 'zzListe']);
	}

	public function testOnlyTheExpectedStateLeavesTheCard(): void {

		foreach([
			'E-mails de justificatifs' => [
				fn(?string $reason) => $this->getEmails($reason),
				NULL, 'Accepté',
				[\company\ProofEmailHistory::SPAM, \company\ProofEmailHistory::UNKNOWN_ADDRESS, \company\ProofEmailHistory::NO_RECIPIENT, \company\ProofEmailHistory::CLOSED, \company\ProofEmailHistory::NO_SENDER]
			],
			'Paiements' => [
				fn(string $status) => $this->getPayments($status),
				\payment\Payment::PAID, 'Payé',
				[\payment\Payment::NOT_PAID, \payment\Payment::FAILED]
			],
			'Ventes importées' => [
				fn(string $status) => $this->getImported($status),
				\selling\ExternalRegister::IMPORTED, 'Importé',
				array_values(array_diff(\selling\ExternalRegisterLib::STATUSES, [\selling\ExternalRegister::IMPORTED]))
			],
			'Demandes d\'aide' => [
				fn(string $status) => $this->getHelps($status),
				\company\AccountingHelp::DONE, 'Traitée',
				array_values(array_diff(\company\AccountingHelp::model()->getPropertyEnum('status'), [\company\AccountingHelp::DONE]))
			],
		] as $list => [$render, $expected, $label, $others]) {

			$badge = $this->getBadge($render($expected));

			$this->assertEquals([$label, TRUE, TRUE], [trim($badge->textContent), $badge->closest('.hide-sm-down') !== NULL, $badge->classList->contains('badge-text-md-down')], $list.' : l\'état attendu, absent du téléphone puis en texte jusqu\'à 991 px');

			foreach($others as $state) {

				$badge = $this->getBadge($render($state));

				$this->assertEquals([NULL, []], [$badge->closest('.hide-sm-down, .util-table-stack-table-only'), array_values(array_filter(iterator_to_array($badge->classList), fn(string $class) => str_starts_with($class, 'badge-text-')))], $list.' : '.$state.' garde sa pastille');

			}

		}

	}

	/** Sans l'état, la carte dit encore quand : la date reste à toutes les largeurs. */
	public function testTheDateTakesThePlaceOfTheExpectedState(): void {

		foreach([
			'E-mails de justificatifs' => $this->getEmails(NULL),
			'Paiements' => $this->getPayments(\payment\Payment::PAID),
			'Ventes importées' => $this->getImported(\selling\ExternalRegister::IMPORTED),
			'Demandes d\'aide' => $this->getHelps(\company\AccountingHelp::DONE),
		] as $list => $row) {
			$this->assertTrue(str_contains($this->getCard($row), '12/12/2026'), $list.' : '.$this->getCard($row));
		}

	}

	/** La carte d'un paiement écrit le client, la source et le moyen, et ne porte aucune des deux classes qui coupent un texte. Une règle CSS qui le couperait ne se voit pas ici. */
	public function testThePaymentCardHasNoTruncatingClass(): void {

		foreach([\payment\Payment::PAID, \payment\Payment::NOT_PAID, \payment\Payment::FAILED] as $status) {

			$row = $this->getPayments($status);

			$this->assertEquals(0, $row->querySelectorAll('.util-table-stack-truncate, .util-text-ellipsis')->length, $status);
			$this->assertTrue(preg_match('/zzClient .+ Espèces/u', $this->getCard($row)) === 1, $status.' : '.$this->getCard($row));

		}

	}

	/** Le dernier échange d'une demande d'aide se lit avec sa date, à côté de l'état le plus long, sans aucune des deux classes qui coupent un texte. */
	public function testTheLastExchangeOfAHelpKeepsItsDate(): void {

		foreach([
			[\help\Message::STRUCTURE, 'Réponse de la structure, 23/12'],
			[\help\Message::TEAM, 'Message de l\'équipe, 23/12'],
		] as [$side, $exchange]) {

			$row = $this->getHelps(\company\AccountingHelp::PROCESSING, $side);

			$this->assertEquals(0, $row->querySelectorAll('.util-table-stack-truncate, .util-text-ellipsis')->length, $exchange);
			$this->assertTrue(str_contains($this->getCard($row), $exchange), $exchange.' : '.$this->getCard($row));

		}

	}

	/** Un justificatif lu ne dit pas son état sur la carte, qui va jusqu'à 991 px. Les autres lectures s'y lisent. */
	public function testAReadProofIsSilentOnTheCard(): void {

		foreach([
			\company\ProofRegister::READ => ['Lu', TRUE],
			\company\ProofRegister::READING => ['En lecture', FALSE],
			\company\ProofRegister::UNREADABLE => ['Illisible', FALSE],
			'' => ['Jamais lu', FALSE],
		] as $reading => [$label, $silent]) {

			$row = $this->getProofs($reading === '' ? NULL : $reading);
			$badge = $this->getBadge($row);

			$this->assertEquals([$label, $silent], [trim($badge->textContent), $badge->closest('.util-table-stack-table-only') !== NULL], $label);

			if($silent === FALSE) {
				$this->assertEquals(NULL, $badge->closest('.hide-sm-down, .util-table-stack-table-only'), $label.' se lit sur la carte, téléphone compris');
			}

			$this->assertTrue($row->closest('.util-table-stack')->classList->contains('util-table-stack-md-down'), $label.' : la liste est en cartes jusqu\'à 991 px');

		}

	}

	/** Le numéro de la structure se lit sur la carte d'un e-mail, sous le nom, et une fois. */
	public function testTheEmailCardTellsTheNumber(): void {

		foreach([NULL, \company\ProofEmailHistory::SPAM] as $reason) {
			$this->assertEquals(1, substr_count($this->getCard($this->getEmails($reason)), '#161138'), 'la carte');
		}

		$table = $this->getEmails(NULL);

		foreach(iterator_to_array($table->querySelectorAll('.util-table-stack-card-only')) as $node) {
			$node->remove();
		}

		$this->assertEquals(1, substr_count($table->textContent, '#161138'), 'le tableau');

	}

	/** Ce que la carte montre au téléphone. */
	private function getCard(\Dom\Element $row): string {

		$row = $row->cloneNode(TRUE);

		foreach(iterator_to_array($row->querySelectorAll('.util-table-stack-table-only, .hide-sm-down')) as $node) {
			$node->remove();
		}

		return trim(preg_replace('/\s+/u', ' ', $row->textContent));

	}

	private function getBadge(\Dom\Element $row): \Dom\Element {

		$badges = $row->querySelectorAll('.badge');

		$this->assertEquals(1, $badges->length, 'un état par rang');

		return $badges->item(0);

	}

	private function getRow(string $html): \Dom\Element {
		return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('tbody > tr, .util-table-row');
	}

	private function getEmails(?string $reason): \Dom\Element {

		return $this->getRow(new \company\ProofEmailHistoryUi()->getList(new \Collection([new \company\ProofEmailHistory([
			'structure' => $this->eStructure,
			'reason' => $reason,
			'fromEmail' => 'camille@example.org',
			'recipient' => NULL,
			'spamScore' => 1.5,
			'createdAt' => '2026-12-12 10:00:00',
		])]), new \Search(), ['total' => 1], 0));

	}

	private function getPayments(string $status): \Dom\Element {

		return $this->getRow(new \payment\AdminUi()->displayPayments(new \Collection([new \payment\Payment([
			'id' => 1,
			'structure' => $this->eStructure,
			'customer' => new \selling\Customer(['id' => 1, 'type' => \selling\Customer::PRO, 'name' => 'zzClient']),
			'source' => \payment\Payment::WALLET,
			'methodName' => 'Espèces',
			'amountIncludingVat' => 40.0,
			'status' => $status,
			'paidAt' => ($status === \payment\Payment::PAID) ? '2026-12-12' : NULL,
			'createdAt' => '2026-12-11 10:00:00',
		])]), 1, 0, new \Search()));

	}

	private function getImported(string $status): \Dom\Element {

		return $this->getRow(new \ReflectionMethod(\selling\ExternalRegisterUi::class, 'getList')->invoke(new \selling\ExternalRegisterUi(), new \Collection([new \selling\ExternalRegister(['id' => 1] + [
			'structure' => $this->eStructure,
			'depositedAt' => '2026-12-12 10:00:00',
			'depositedBy' => new \user\User(),
			'document' => 7,
			'type' => NULL,
			'amountIncludingVat' => 40.0,
			'sale' => new \selling\Sale(),
			'status' => $status,
			'files' => 0,
			'doubts' => new \Set(0),
			'corrected' => new \Set(0),
			'refusal' => \selling\ExternalRegister::model()->getPropertyEnum('refusal')[0],
		] + array_fill_keys(\selling\ExternalRegister::model()->getProperties(), NULL))])));

	}

	private function getProofs(?string $reading): \Dom\Element {

		return $this->getRow(new \ReflectionMethod(\company\ProofRegisterUi::class, 'getList')->invoke(new \company\ProofRegisterUi(), new \Collection([new \company\ProofRegister([
			'id' => 1,
			'structure' => $this->eStructure,
			'proof' => 7,
			'type' => \company\ProofRegister::PDF,
			'files' => 1,
			'size' => 1000,
			'depositedAt' => '2026-12-12 10:00:00',
			'depositedBy' => new \user\User(),
			'reading' => $reading,
			'readDelay' => 90,
			'corrected' => new \Set(0),
			'outcome' => \company\ProofRegister::OPERATION,
			'suggestionAccepted' => FALSE,
		] + array_fill_keys(\company\ProofRegister::model()->getProperties(), NULL))])));

	}

	private function getHelps(string $status, ?string $lastSentSide = NULL): \Dom\Element {

		return $this->getRow(new \company\AccountingHelpUi()->displayForAdmin(new \Collection([new \company\AccountingHelp([
			'id' => 1,
			'structure' => $this->eStructure,
			'user' => new \user\User(['id' => 1, 'firstName' => 'zzCamille', 'lastName' => 'zzTest']),
			'status' => $status,
			'unread' => FALSE,
			'lastSentSide' => $lastSentSide,
			'lastSentAt' => ($lastSentSide === NULL) ? NULL : '2026-12-23 10:00:00',
			'createdAt' => '2026-12-12 10:00:00',
		])])));

	}

}
?>
