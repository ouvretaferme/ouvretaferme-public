<?php
namespace journal;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le livre-journal rendu comme sa page le rend, sans le gabarit, sur un exercice vidé de ses écritures.
 *
 * Un trait hors d'un `.t.php`, que le lanceur instancierait : la classe qui en fait `use` déclare `STRUCTURE`.
 */
trait JournalListFixture {

	use \structure\PageReplayFixture;

	const DATE = '2026-06-15';

	protected \financialYear\FinancialYear $eFinancialYear;

	public function setUp(): void {

		parent::setUp();

		$this->eFinancialYear = $this->financialYearByYear('2026');

		// Sans le Lib, qui refuse de supprimer une écriture validée : le cas ne compte que ce qu'il pose
		Operation::model()
			->whereFinancialYear($this->eFinancialYear)
			->delete();

	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	protected function getPath(string $html): \DOMXPath {

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);

		return new \DOMXPath($document);

	}

	protected function getUser(): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f5.admin@example.org')
			->get();

	}

	protected function renderJournal(array $input, string $label): string {

		$eUser = $this->getUser();

		$request = 'journal/operations';
		$name = '/@/journal/livre-journal';

		$thrown = $this->replayPage($request, $name, 'GET', $eUser, $input + [
			'financialYear' => (string)$this->eFinancialYear['id'],
			'structure' => (string)self::STRUCTURE,
		]);

		if($this->assertTrue($thrown instanceof \ViewAction, $label.' : le livre-journal s\'ouvre ('.$this->describeThrown($thrown).')') === FALSE) {
			return '';
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$view = $this->getView($request, $name);

		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		// La page a rendu la session : sans le compte, l'écran se dessinerait comme pour qui ne tient pas la comptabilité
		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		$level = ob_get_level();
		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {

			\user\ConnectionLib::setOnline($eUserOnline);

			$html = '';

			while(ob_get_level() > $level) {
				$html = ob_get_clean().$html;
			}

		}

		return $html;

	}

	/**
	 * Un groupe, une ligne par `[compte, montant, journal, date, valeurs]`, le débit positif et le crédit négatif. Les valeurs
	 * remplacent celles que le cas ne nomme pas.
	 */
	protected function createGroup(array $lines, string $hashLetter = JournalSetting::HASH_LETTER_WRITE): string {

		$hash = OperationLib::generateHash($hashLetter);
		$eJournalCode = JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_OD);

		foreach($lines as $line) {

			[$class, $amount] = $line;

			OperationLib::createFromValues(($line[4] ?? []) + [
				'financialYear' => $this->eFinancialYear['id'],
				'journalCode' => ($line[2] ?? $eJournalCode)['id'],
				'hash' => $hash,
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $line[3] ?? self::DATE,
				'description' => 'Groupe posé par le test',
				'document' => 'PIECE',
				'type' => ($amount > 0) ? Operation::DEBIT : Operation::CREDIT,
				'amount' => abs($amount),
				'vatRate' => 0,
			]);

		}

		return $hash;

	}

	protected function setRegime(string $accountingMode, bool $hasVat): void {

		// Sans build() : le cas pose l'assujettissement, que le formulaire de la configuration n'a pas à valider ici
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		// Sans build() : le cas pose le régime d'un exercice qui a déjà des écritures, ce que l'écran refuserait
		\financialYear\FinancialYear::model()
			->whereId($this->eFinancialYear['id'])
			->update([
				'accountingMode' => $accountingMode,
				'accountingType' => \financialYear\FinancialYear::CASH,
				'status' => \financialYear\FinancialYear::OPEN,
			]);

		$this->eFinancialYear['accountingMode'] = $accountingMode;
		$this->eFinancialYear['accountingType'] = \financialYear\FinancialYear::CASH;

		\structure\ConfigurationLib::forget($this->eStructure);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		\account\AccountLib::emptyCache($this->eStructure, $this->eFinancialYear);

	}

	protected function setStatus(string $status): void {

		// Sans la clôture, qui refuserait ces groupes : le parc a des exercices clos avant qu'elle les contrôle
		\financialYear\FinancialYear::model()
			->whereId($this->eFinancialYear['id'])
			->update(['status' => $status]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

}
?>
