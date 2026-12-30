<?php
namespace financialYear;

/**
 * La réponse donnée pour chaque écriture à l'écran d'ouverture (`OpeningReversalLib::getEntriesToAnswer()`), envoyée par la
 * vraie page, puis la TVA de la première déclaration de 2027 sur la CA3, le 3517-S et le 3517-AGR : comptée une fois.
 *
 * Lancement : dev/test package=financialYear file=OpeningReversalAnswer
 */
class OpeningReversalAnswerTest extends OpeningReversalFixtureTest {

	const REVERSED = '0';
	const KEPT = '1';

	/** Une vente et un achat, puis la facture qui remplace l'écriture extournée. */
	public function testTaxIsCountedOnceWithEachAnswer(): void {

		foreach(['vente' => [$this->writeSale(...), -20.0], 'achat' => [$this->writePurchase(...), 20.0]] as $label => [$write, $vatReversed]) {

			$this->eachForm(function(string $cerfa) use($label, $write) {

				[$hash] = $this->writeEntries(fn() => $write(self::DECEMBER, 100.0));
				$this->declareEntry($hash);

				$this->assertOpened($this->openByPage([$hash => self::KEPT]), $cerfa.', '.$label.' définitive');
				$this->assertEquals(0, $this->getReversals()->count(), $cerfa.', '.$label.' définitive : aucune ligne extournée');
				$this->assertVat(0.0, $cerfa, $label.' définitive');

			});

			$this->eachForm(function(string $cerfa) use($label, $write, $vatReversed) {

				[$hash] = $this->writeEntries(fn() => $write(self::DECEMBER, 100.0));
				$this->declareEntry($hash);

				$this->assertOpened($this->openByPage([$hash => self::REVERSED]), $cerfa.', '.$label.' provisoire');
				$this->assertEquals(3, $this->getReversals()->count(), $cerfa.', '.$label.' provisoire : les trois lignes extournées');
				$this->assertVat($vatReversed, $cerfa, $label.' provisoire, avant sa facture');

				$write(self::JANUARY, 100.0);
				$this->assertVat(0.0, $cerfa, $label.' provisoire, puis sa facture');

			});

		}

	}

	/** L'exercice s'ouvre avant le dépôt de sa dernière déclaration, qui prend ensuite l'écriture. */
	public function testDepositAfterTheOpening(): void {

		foreach([self::KEPT => 0.0, self::REVERSED => -20.0] as $answer => $vat) {

			$this->eachForm(function(string $cerfa) use($answer, $vat) {

				$label = 'vente '.($answer === (int)self::KEPT ? 'définitive' : 'provisoire');

				[$hash] = $this->writeEntries(fn() => $this->writeSale(self::DECEMBER, 100.0));

				$this->closeBeforeOpening();
				$this->assertEquals([$hash], array_keys($this->getEntriesOfScreen()), $cerfa.' : la question est posée avant le dépôt');
				$this->assertOpened($this->openByPage([$hash => (string)$answer]), $cerfa.', '.$label);

				$eDeclaration = $this->deposit($cerfa);

				$this->assertEquals(20.0, round((float)$eDeclaration['data']['0207'], 2), $cerfa.', '.$label.' : la dernière déclaration de 2026 prend la taxe');
				$this->assertEquals([$eDeclaration['id']], array_values(array_unique(\journal\Operation::model()->select(['vatDeclaration'])->whereHash($hash)->whereAccountLabel('44571000')->getCollection()->makeArray(fn($eOperation) => $eOperation['vatDeclaration']['id'] ?? NULL))), $cerfa.', '.$label.' : et la rattache');

				$this->assertVat($vat, $cerfa, $label.', après le dépôt');

				if($vat !== 0.0) {
					$this->writeSale(self::JANUARY, 100.0);
					$this->assertVat(0.0, $cerfa, $label.', après le dépôt, puis sa facture');
				}

			});

		}

	}

	/** L'écriture entière suit la réponse : la ligne au 44552 ne se sépare pas des autres. */
	public function testEntryWithVatToReverse(): void {

		$mixed = [['6011', 100.0, ['vatRate' => 20.0]], ['44566', 20.0, ['base' => 0]], ['6257', 15.0], ['44552', -15.0], ['401', -120.0]];
		$alone = [['6257', 15.0], ['44552', -15.0]];

		foreach(['44552 et achat' => [$mixed, 20.0], '44552 seul' => [$alone, 0.0]] as $label => [$lines, $vatReversed]) {

			foreach([self::KEPT, self::REVERSED] as $answer) {

				$this->eachForm(function(string $cerfa) use($label, $lines, $vatReversed, $answer) {

					[$hash] = $this->writeEntries(fn() => $this->write(self::DECEMBER, $lines));
					$this->declareEntry($hash);

					// Soldée avant la clôture : son à-nouveau entrerait sinon dans la première déclaration
					$this->write('2026-12-31', [['44552', 15.0], ['44551', -15.0]]);

					$isKept = ((string)$answer === self::KEPT);

					$this->assertOpened($this->openByPage([$hash => (string)$answer]), $cerfa.', '.$label);
					$this->assertEquals($isKept ? 0 : count($lines), $this->getReversals()->count(), $cerfa.', '.$label.' : lignes extournées');
					$this->assertVat($isKept ? 0.0 : $vatReversed, $cerfa, $label.($isKept ? ', définitive' : ', provisoire'));

				});

			}

		}

	}

	/** Deux ventes et un achat du même journal : seules les écritures provisoires s'extournent. */
	public function testAnswersDifferInTheSameJournal(): void {

		$this->eachForm(function(string $cerfa) {

			[$hashKept, $hashReversed, $hashPurchase] = $this->writeEntries(
				fn() => $this->writeSale(self::DECEMBER, 100.0),
				fn() => $this->writeSale(self::DECEMBER, 300.0),
				fn() => $this->writePurchase(self::DECEMBER, 50.0),
			);

			$this->assertOpened($this->openByPage([$hashKept => self::KEPT, $hashReversed => self::REVERSED, $hashPurchase => self::KEPT]), $cerfa);
			$this->assertEquals(['41100000' => -360.0, '44571000' => 60.0, '70110000' => 300.0], $this->getSortedTotals(), $cerfa.' : la seule vente de 300');

			// Les trois écritures sont dans la dernière déclaration de 2026
			$this->deposit($cerfa);
			$this->assertVat(-60.0, $cerfa, 'la seule vente de 300 est reprise');

		});

	}

	/** Ce que l'écran n'a pas demandé ne garde rien : une empreinte inconnue, une constatation, une écriture sans taxe. */
	public function testAnswerOutsideTheScreenIsIgnored(): void {

		$this->restart(FinancialYear::ACCOUNTING, TRUE, \vat\Declaration::CA3, FinancialYear::ACCRUAL);

		$hashAccrual = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ACCRUAL);

		[$hashSale, $hashWithoutTax, $hashWritten] = $this->writeEntries(
			fn() => $this->writeSale(self::DECEMBER, 100.0),
			fn() => $this->write(self::DECEMBER, [['7011', -40.0], ['411', 40.0]]),
			// Une constatation corrigée à la main : sa taxe est à un compte que l'écran demanderait
			fn() => $this->write(self::DECEMBER, [['6011', 70.0, ['vatRate' => 20.0]], ['44566', 14.0, ['base' => 0]], ['408', -84.0]]),
		);

		\journal\Operation::model()->whereHash($hashWritten)->update(['hash' => $hashAccrual]);

		$this->closeBeforeOpening();
		$this->assertEquals([$hashSale], array_keys($this->getEntriesOfScreen()), 'la seule vente a une question');

		$thrown = $this->openByPage([
			$hashSale => self::REVERSED,
			$hashWithoutTax => self::KEPT,
			$hashAccrual => self::KEPT,
			'0123456789abcdef0123' => self::KEPT,
			'0 OR 1=1' => self::KEPT,
		]);

		$this->assertOpened($thrown, 'réponses étrangères à l\'écran');
		$this->assertEquals(8, $this->getReversals()->count(), 'la vente, l\'écriture sans taxe et la constatation sont extournées');
		$this->assertEquals(0.0, $this->getBalance('408'), 'la constatation est extournée aussi : son à-nouveau est soldé');

	}

	/** Un refus se lit sur la ligne sans réponse, n'écrit rien, et l'envoi complété ouvre l'exercice. */
	public function testMissingAnswerIsRefusedOnItsLine(): void {

		$this->restart(FinancialYear::ACCOUNTING, TRUE, \vat\Declaration::CA3, FinancialYear::ACCRUAL);

		[$hashAnswered, $hashMissing, $hashInvalid, $hashArray] = $this->writeEntries(
			fn() => $this->writeSale(self::DECEMBER, 100.0),
			fn() => $this->writeSale(self::DECEMBER, 200.0),
			fn() => $this->writePurchase(self::DECEMBER, 50.0),
			fn() => $this->writePurchase(self::DECEMBER, 60.0),
		);

		$this->closeBeforeOpening();

		$thrown = $this->openByPage([$hashAnswered => self::KEPT, $hashInvalid => '2', $hashArray => ['1']]);

		$this->assertTrue($thrown instanceof \FailAction, 'l\'ouverture est refusée ('.$this->describeThrown($thrown).')');

		if($thrown instanceof \FailAction) {
			$this->assertEquals(self::sort([
				['OpeningReversal::kept.empty', 'kept['.$hashMissing.']'],
				['OpeningReversal::kept.empty', 'kept['.$hashInvalid.']'],
				['OpeningReversal::kept.empty', 'kept['.$hashArray.']'],
			]), self::sort(array_map(fn(array $fail) => [$fail[1], $fail[3]], $thrown->getFailWatch()->get())), 'un refus par ligne sans réponse');
		}

		// Le compteur d'échecs garderait ce refus pour l'envoi suivant
		unset($thrown);

		// `lime.js` écrit le message dans chaque élément qui porte le nom refusé
		$document = $this->readScreen();

		foreach([$hashMissing, $hashInvalid, $hashArray] as $hash) {

			$nodes = $document->querySelectorAll('[data-wrapper~="kept['.$hash.']"]');

			$this->assertEquals(1, $nodes->length, $hash.' : le refus paraît une fois');
			$this->assertEquals(2, $nodes->item(0)?->closest('tr')?->querySelectorAll('input[name="kept['.$hash.']"]')->length, $hash.' : sur le rang de ses deux réponses');

		}

		$this->assertEquals(0, \journal\Operation::model()->whereFinancialYear($this->eFinancialYearNext)->count(), 'aucune écriture en 2027');
		$this->assertEquals(NULL, FinancialYearLib::getById($this->eFinancialYearNext['id'])['openDate'], 'l\'exercice attend toujours son ouverture');

		$thrown = $this->openByPage([$hashAnswered => self::KEPT, $hashMissing => self::REVERSED, $hashInvalid => self::KEPT, $hashArray => self::KEPT]);

		$this->assertOpened($thrown, 'l\'envoi complété');
		$this->assertEquals(3, $this->getReversals()->count(), 'la vente de 200 est extournée');

	}

	/** Le journal décoché ne s'extourne pas, qu'une réponse soit donnée ou non. */
	public function testUncheckedJournalNeedsNoAnswer(): void {

		foreach(['sans réponse' => NULL, 'avec une réponse' => self::REVERSED] as $label => $answer) {

			$this->eachForm(function(string $cerfa) use($label, $answer) {

				[$hash] = $this->writeEntries(fn() => $this->writeSale(self::DECEMBER, 100.0));
				$this->declareEntry($hash);

				$this->assertOpened($this->openByPage(($answer === NULL) ? [] : [$hash => $answer], ['']), $cerfa.', journal décoché, '.$label);
				$this->assertEquals(0, $this->getReversals()->count(), $cerfa.', journal décoché, '.$label.' : aucune extourne');
				$this->assertVat(0.0, $cerfa, 'journal décoché, '.$label);

			});

		}

	}

	/** Un achat au 401 définitif, réglé au 401 : la charge et la taxe comptées une fois, le tiers soldé. */
	public function testKeptPurchaseIsSettledOnItsThirdParty(): void {

		foreach([
			'engagement' => [FinancialYear::ACCRUAL, FinancialYear::ACCRUAL, '401'],
			'engagement, 408 sans facture à venir' => [FinancialYear::ACCRUAL, FinancialYear::ACCRUAL, '408'],
			'trésorerie' => [FinancialYear::CASH, FinancialYear::CASH, '401'],
			'engagement puis trésorerie' => [FinancialYear::ACCRUAL, FinancialYear::CASH, '401'],
		] as $label => [$type, $typeNext, $class]) {

			foreach(array_keys(self::FORMS) as $cerfa) {

				$this->restart(FinancialYear::ACCOUNTING, TRUE, $cerfa, $type);

				[$hash] = $this->writeEntries(fn() => $this->write(self::DECEMBER, [['6011', 100.0, ['vatRate' => 20.0]], ['44566', 20.0, ['base' => 0]], [$class, -120.0]]));
				$this->declareEntry($hash);
				$this->closeBeforeOpening(['accountingType' => $typeNext]);

				$this->assertOpened($this->openByPage([$hash => self::KEPT]), $cerfa.', '.$label);
				$this->assertEquals(-120.0, $this->getBalance($class), $cerfa.', '.$label.' : la dette est reprise en 2027');

				$this->write(self::JANUARY, [[$class, 120.0], ['512', -120.0]]);

				$this->assertEquals(0.0, $this->getBalance($class), $cerfa.', '.$label.' : le tiers est soldé');
				$this->assertEquals(0.0, $this->getBalance('6011'), $cerfa.', '.$label.' : aucune charge en 2027');
				$this->assertVat(0.0, $cerfa, $label.', définitive puis réglée');

			}

		}

	}

	/** De trésorerie vers l'engagement, seules les constatations s'extournent : aucune question. */
	public function testCashToAccrualAsksNothing(): void {

		foreach(array_keys(self::FORMS) as $cerfa) {

			$this->restart(FinancialYear::ACCOUNTING, TRUE, $cerfa, FinancialYear::CASH);

			[$hash] = $this->writeEntries(fn() => $this->writeSale(self::DECEMBER, 100.0));
			$this->declareEntry($hash);
			$this->closeBeforeOpening(['accountingType' => FinancialYear::ACCRUAL]);

			$this->assertEquals([], $this->getEntriesOfScreen(), $cerfa.' : aucune question');
			$this->assertOpened($this->openByPage([]), $cerfa.', trésorerie vers engagement');
			$this->assertEquals(0, $this->getReversals()->count(), $cerfa.' : la vente ne s\'extourne pas');
			$this->assertVat(0.0, $cerfa, 'trésorerie vers engagement');

		}

	}

	/** Au bilan d'entrée, tout s'extourne sans question, et une réponse n'y change rien. */
	public function testEntryBalanceReversesEverything(): void {

		$this->restart(FinancialYear::ACCOUNTING, TRUE, \vat\Declaration::CA12A, FinancialYear::ACCRUAL);

		FinancialYear::model()->update($this->eFinancialYear, ['taxSystem' => FinancialYear::MICRO_BA]);
		FinancialYearLib::deleteCache($this->eStructure);

		[$hash] = $this->writeEntries(fn() => $this->writeSale(self::DECEMBER, 100.0));
		$this->closeBeforeOpening(['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE]);

		$this->assertTrue(EntryBalanceLib::isEntryBalance(FinancialYearLib::getById($this->eFinancialYear['id']), FinancialYearLib::getById($this->eFinancialYearNext['id'])), 'le décor a un bilan d\'entrée');
		$screen = $this->getScreen();
		$this->assertTrue(str_contains($screen, 'data-reversal-entry="'.$hash.'"'), 'l\'écran montre l\'extourne de la vente');
		$this->assertFalse(str_contains($screen, 'kept['), 'l\'écran ne pose aucune question');

		$this->assertOpened($this->openByPage([$hash => self::KEPT]), 'bilan d\'entrée');
		$this->assertEquals(3, $this->getReversals()->count(), 'la vente est extournée');

	}

	/** Une question par écriture à taxe et son montant, une réponse par colonne, aucune cochée d'avance. */
	public function testScreen(): void {

		$this->restart(FinancialYear::ACCOUNTING, TRUE, \vat\Declaration::CA3, FinancialYear::ACCRUAL);

		$hashes = $this->writeEntries(
			fn() => $this->writeSale(self::DECEMBER, 100.0),
			fn() => $this->writePurchase(self::DECEMBER, 200.0),
			fn() => $this->write(self::DECEMBER, [['2154', 1000.0, ['vatRate' => 20.0]], ['44562', 200.0, ['base' => 0]], ['6241', 50.0], ['404', -1250.0]]),
			fn() => $this->write(self::DECEMBER, [['7011', -500.0, ['vatRate' => 20.0]], ['44571', -100.0, ['base' => 0]], ['6222', 60.0], ['411', 540.0]]),
			fn() => $this->write(self::DECEMBER, [['44566', 30.0], ['44552', -30.0]]),
			fn() => $this->write(self::DECEMBER, [['7011', -40.0], ['411', 40.0]]),
		);

		$this->closeBeforeOpening();

		$expected = array_combine(array_slice($hashes, 0, 5), [120.0, 240.0, 1250.0, 600.0, 30.0]);
		$this->assertEquals($expected, array_map(fn(array $entry) => $entry['amount'], $this->getEntriesOfScreen()), 'une question par écriture à taxe, avec son total');

		$cards = $this->readScreen()->querySelectorAll('.util-card[data-reversal-journal]');
		$this->assertEquals(1, $cards->length, 'une carte pour le seul journal');

		$card = $cards->item(0);
		$columns = self::getTexts($card?->querySelectorAll('thead th'));
		$this->assertEquals(['Date', 'Pièce', 'Libellé', 'Montant', 'Provisoire', 'Définitive'], $columns, 'une colonne par réponse');
		$this->assertEquals(5, $card?->querySelectorAll('tbody tr')->length, 'un rang par écriture, aucun pour celle qui n\'a pas de taxe');

		foreach(array_keys($expected) as $hash) {

			$answers = [];

			foreach($card?->querySelectorAll('input[name="kept['.$hash.']"]') ?? [] as $input) {

				$cell = $input->closest('td');
				$position = 0;

				for($previous = $cell->previousElementSibling; $previous !== NULL; $previous = $previous->previousElementSibling) {
					$position++;
				}

				$answers[$columns[$position]] = $input->getAttribute('value');

				$this->assertEquals('radio', $input->getAttribute('type'), $hash.' : une seule réponse à la fois');
				$this->assertFalse($input->hasAttribute('checked'), $hash.' : aucune réponse cochée');
				$this->assertFalse($input->hasAttribute('required'), $hash.' : le navigateur laisse partir l\'envoi, et le refus se lit sur chaque ligne sans réponse');
				$this->assertEquals([$columns[$position]], self::getTexts($cell->querySelectorAll('label')), $hash.' : et la carte du téléphone l\'écrit');

			}

			$this->assertEquals(['Provisoire' => self::REVERSED, 'Définitive' => self::KEPT], $answers, $hash.' : chaque réponse sous sa colonne');

		}

	}

	/** Ce que veulent dire les deux réponses se lit une fois par carte, avant le tableau, avec l'aide dans un autre onglet. */
	public function testScreenExplainsOnce(): void {

		$this->restart(FinancialYear::ACCOUNTING, TRUE, \vat\Declaration::CA3, FinancialYear::ACCRUAL);

		$this->writeEntries(
			fn() => $this->writeSale(self::DECEMBER, 100.0),
			fn() => $this->writePurchase(self::DECEMBER, 200.0),
			fn() => $this->write(self::DECEMBER, [['2154', 1000.0, ['vatRate' => 20.0]], ['44562', 200.0, ['base' => 0]], ['404', -1200.0]]),
		);

		// Un second journal extournable : une carte de plus, avec sa propre explication
		$eJournalCodeOther = new \journal\JournalCode(['code' => 'EX2', 'name' => 'Extourne 2', 'isReversable' => TRUE]);
		\journal\JournalCodeLib::create($eJournalCodeOther);
		$hashOther = $this->writeSale(self::DECEMBER, 300.0);
		\journal\Operation::model()->whereHash($hashOther)->update(['journalCode' => $eJournalCodeOther]);

		$this->closeBeforeOpening();

		$cards = $this->readScreen()->querySelectorAll('.util-card[data-reversal-journal]');
		$this->assertEquals(2, $cards->length, 'une carte par journal');

		foreach($cards as $card) {

			$journal = 'journal '.$card->getAttribute('data-reversal-journal');

			$this->assertEquals(1, substr_count($card->textContent, 'extournée au 01/01/2027.'), $journal.' : la date de l\'extourne, une fois');
			$this->assertEquals('P', $card->querySelector('table')?->previousElementSibling?->nodeName, $journal.' : l\'explication est entre le titre et le tableau');

			$links = $card->querySelectorAll('a.util-help-link');

			$this->assertEquals(1, $links->length, $journal.' : un seul lien vers l\'aide');
			$this->assertEquals('P', $links->item(0)?->parentElement?->nodeName, $journal.' : dans l\'explication');
			$this->assertEquals(\learning\HelpUi::url('cloture-ouverture').'#section-provisoire-definitive', $links->item(0)?->getAttribute('href'), $journal.' : vers la partie qui explique les deux réponses');
			$this->assertEquals('_blank', $links->item(0)?->getAttribute('target'), $journal.' : sans quitter l\'écran');

		}

	}

	/** Les pièces du cas, au journal extournable, par leur empreinte. */
	private function writeEntries(\Closure ...$writes): array {

		$this->createReversableJournal();
		$hashes = array_map(fn(\Closure $write) => $write(), $writes);
		$this->moveToReversableJournal();

		return $hashes;

	}

	private function getEntriesOfScreen(): array {

		[, $ccOperationReversed] = OpeningLib::getReversableData(FinancialYearLib::getById($this->eFinancialYear['id']), FinancialYearLib::getById($this->eFinancialYearNext['id']), '');

		return OpeningReversalLib::getEntriesToAnswer($ccOperationReversed);

	}

	private function readScreen(): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$this->getScreen().'</body></html>', LIBXML_NOERROR);
	}

	private static function getTexts(?\Dom\NodeList $nodes): array {
		return array_map(fn(\Dom\Node $node) => trim($node->textContent), iterator_to_array($nodes ?? []));
	}

	/** L'écran d'ouverture, par sa page et sa vue. */
	private function getScreen(): string {

		$data = new \stdClass();
		$thrown = $this->replayPage('financialYear/index', 'open', 'GET', \user\ConnectionLib::getOnline(), ['id' => (string)$this->eFinancialYearNext['id'], 'structure' => (string)static::STRUCTURE], data: $data);

		$this->assertTrue($thrown instanceof \ViewAction, 'l\'écran d\'ouverture s\'affiche ('.$this->describeThrown($thrown).')');

		$view = $this->getView('financialYear/index', 'open');
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		$level = ob_get_level();
		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {

			$screen = '';

			while(ob_get_level() > $level) {
				$screen = ob_get_clean().$screen;
			}

		}

		return $screen;

	}

	/** Dépose la dernière déclaration de 2026, l'exercice 2027 déjà ouvert. */
	private function deposit(string $cerfa): \vat\Declaration {

		[$from, $to] = ($cerfa === \vat\Declaration::CA3) ? ['2026-12-01', '2026-12-31'] : ['2026-01-01', '2026-12-31'];

		$data = \vat\VatLib::getVatDataToSave($this->eStructure, $this->eFinancialYearPrevious, \vat\VatLib::getSearchForPeriod($from, $to), [], FALSE);
		\vat\DeclarationLib::saveCerfa($this->eStructure, $this->eFinancialYearPrevious, $from, $to, $data, '2027-02-28');
		\vat\DeclarationLib::declare(\vat\DeclarationLib::getByDates($from, $to));

		$eDeclaration = \vat\DeclarationLib::getByDates($from, $to);
		$this->assertEquals(\vat\Declaration::DECLARED, $eDeclaration['status'], $cerfa.' : la déclaration de 2026 est déposée');

		return $eDeclaration;

	}

	private function getSortedTotals(): array {

		$totals = $this->getTotals();
		ksort($totals);

		return $totals;

	}

	/** Le solde d'une classe en 2027, à-nouveaux compris, débit positif. */
	private function getBalance(string $class): float {

		$balance = 0.0;

		foreach(\journal\Operation::model()->select(['type', 'amount'])->whereFinancialYear($this->eFinancialYear)->whereAccountLabel('LIKE', $class.'%')->getCollection() as $eOperation) {
			$balance += ($eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1) * $eOperation['amount'];
		}

		return round($balance, 2);

	}

}
