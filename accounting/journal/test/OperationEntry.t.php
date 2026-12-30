<?php
namespace journal;

require_once __DIR__.'/JournalListFixture.php';

/**
 * La fiche d'une écriture en partie double. Sa tête dit ce que toutes les lignes ont en commun, et n'écrit sur toutes que ce
 * qui y a la même valeur : l'enregistrement le relit. Une valeur propre à une ligne se corrige sur elle.
 *
 * Décor : F5, exercice 2026 vidé de ses écritures.
 *
 * Lancement : dev/test package=journal file=OperationEntry
 */
class OperationEntryTest extends \account\AccountingTest {

	use JournalListFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testTheHeadSaysWhatTheLinesShare(): void {

		foreach([[\financialYear\FinancialYear::ACCOUNTING, TRUE], [\financialYear\FinancialYear::ACCOUNTING, FALSE]] as [$accountingMode, $hasVat]) {

			$this->setRegime($accountingMode, $hasVat);

			$case = ($hasVat ? 'assujettie' : 'non assujettie').' : ';
			$eThirdParty = $this->createThirdParty('Moulin');

			$hash = $this->createGroup([
				['607', 100.0, NULL, NULL, ['description' => 'Farine']],
				['607', 20.0, NULL, NULL, ['description' => 'Levure']],
				['401', -120.0, NULL, NULL, ['description' => 'Farine', 'thirdParty' => $eThirdParty['id']]],
			]);

			// La même fiche depuis chacune de ses lignes
			foreach($this->getLines($hash) as $position => $eOperation) {

				$path = $this->open($eOperation);

				$this->assertEquals('Plusieurs libellés', $this->readRow($path, 'Libellé'), $case.'libellé, ligne '.$position);
				$this->assertEquals('15/06/2026', $this->readRow($path, 'Date'), $case.'date, ligne '.$position);
				$this->assertEquals('PIECE', $this->readRow($path, 'Pièce'), $case.'pièce, ligne '.$position);
				$this->assertEquals($eThirdParty['name'], $this->readRow($path, 'Tiers'), $case.'tiers, ligne '.$position);
				$this->assertEquals('120,00 €', $this->readRow($path, 'Total'), $case.'total, ligne '.$position);
				$this->assertEquals('Lignes 3', $this->readTitle($path), $case.'lignes, ligne '.$position);

			}

		}

	}

	/** Un à-nouveau à plusieurs libellés, et une facture à deux libellés : la valeur commune ne s'impose pas. */
	public function testTheHeadNeverOverwritesALine(): void {

		$cases = [
			'à-nouveau repris' => [$this->createOpening(17), 17, \NotExpectedAction::class],
			'à-nouveau saisi' => [$this->createOpening(17, JournalSetting::HASH_LETTER_WRITE), 17, \FailAction::class],
			'facture' => [$this->createGroup([['607', 100.0, NULL, NULL, ['description' => 'Farine']], ['401', -100.0, NULL, NULL, ['description' => 'Moulin']]]), 2, \FailAction::class],
		];

		foreach($cases as $case => [$hash, $count, $refusal]) {

			$before = $this->readLines($hash, ['description', 'document', 'thirdParty']);
			$this->assertEquals($count, count($before), $case.' : lignes du décor');

			$this->assertFalse(in_array('description', $this->getCommonProperties($this->open($this->getLines($hash)->first())), TRUE), $case.' : la tête n\'ouvre pas le libellé');
			$this->assertEquals($refusal, get_class($this->openPanel($hash, ['description'])), $case.' : l\'adresse du panneau est refusée');
			$this->assertEquals($refusal, get_class($this->post([$hash], 'description', 'Imposé')), $case.' : l\'envoi est refusé');
			$this->assertEquals($before, $this->readLines($hash, ['description', 'document', 'thirdParty']), $case.' : aucune ligne ne change');

		}

	}

	public function testTheHeadWritesAValueTheLinesShare(): void {

		$hash = $this->createGroup([['607', 100.0], ['401', -100.0]]);
		$hashOther = $this->createGroup([['607', 30.0], ['401', -30.0]]);

		$path = $this->open($this->getLines($hash)->first());

		$this->assertEquals(['description', 'document', 'thirdParty'], $this->getCommonProperties($path), 'la tête ouvre les trois');
		$this->assertEquals([], $this->getQuickProperties($path), 'et aucune ligne ne les répète');
		$this->assertTrue($this->openPanel($hash, ['description']) instanceof \ViewAction, 'le panneau s\'ouvre');

		$this->assertTrue($this->post([$hash], 'description', 'Farine de blé') instanceof \ReloadAction, 'le libellé s\'enregistre');
		$this->assertEquals([['Farine de blé'], ['Farine de blé']], $this->readLines($hash, ['description']), 'sur toutes les lignes');
		$this->assertEquals([['Groupe posé par le test'], ['Groupe posé par le test']], $this->readLines($hashOther, ['description']), 'et sur aucune autre écriture');

	}

	/** Les lignes avaient la même valeur à l'ouverture, une autre personne en change une avant l'envoi. */
	public function testAValueChangedSinceTheOpeningIsRefused(): void {

		$hash = $this->createGroup([['607', 100.0], ['401', -100.0]]);

		$this->assertTrue($this->openPanel($hash, ['description']) instanceof \ViewAction, 'le panneau s\'ouvre');

		$this->updateLine($this->getLines($hash)->last(), ['description' => 'Moulin']);

		$this->assertTrue($this->isChangedRefused($this->post([$hash], 'description', 'Imposé')), 'l\'envoi est refusé');
		$this->assertTrue($this->isChangedRefused($this->openPanel($hash, ['description'])), 'le panneau, ouvert depuis la page périmée, le dit de même');
		$this->assertEquals([['Groupe posé par le test'], ['Moulin']], $this->readLines($hash, ['description']), 'rien n\'est écrit');

		$this->updateLine($this->getLines($hash)->last(), ['description' => 'Groupe posé par le test']);

		$this->assertTrue($this->post([$hash], 'description', 'Farine') instanceof \ReloadAction, 'le même envoi passe une fois la valeur redevenue commune');

	}

	/** La barre du livre-journal, qui montre toutes les lignes avant l'envoi, garde le droit d'écrire sur des valeurs différentes. */
	public function testTheSelectionStillWritesDifferentValues(): void {

		$hash = $this->createGroup([['607', 100.0, NULL, NULL, ['description' => 'Farine']], ['401', -100.0]]);
		$hashOther = $this->createGroup([['607', 30.0], ['401', -30.0]]);

		$this->assertTrue($this->isChangedRefused($this->post([$hash, $hashOther], 'document', 'F-1')), 'depuis une tête, deux écritures sont refusées');
		$this->assertTrue($this->post([$hash, $hashOther], 'description', 'Imposé', FALSE) instanceof \ReloadAction, 'depuis la barre, elles passent');
		$this->assertEquals([['Imposé'], ['Imposé']], $this->readLines($hash, ['description']), 'la sélection écrit sur toutes les lignes');

	}

	/** Le panneau de la pièce poste aussi sa date : deux dates sous un même numéro seraient remplacées par une seule. */
	public function testADifferentDocumentDateKeepsTheDocument(): void {

		$hash = $this->createGroup([['607', 100.0, NULL, NULL, ['documentDate' => '2026-06-01']], ['401', -100.0, NULL, NULL, ['documentDate' => '2026-06-02']]]);

		$this->assertEquals(['description', 'thirdParty'], $this->getCommonProperties($this->open($this->getLines($hash)->first())), 'la tête n\'ouvre pas la pièce');
		$this->assertTrue($this->isChangedRefused($this->post([$hash], 'document', 'F-1')), 'l\'envoi est refusé');
		$this->assertEquals([['PIECE', '2026-06-01'], ['PIECE', '2026-06-02']], $this->readLines($hash, ['document', 'documentDate']), 'les deux dates restent');

		$lines = $this->readTable($this->open($this->getLines($hash)->first()));

		$this->assertTrue(str_contains($lines[0], 'Pièce du 01/06/2026'), 'la charge dit la sienne : '.$lines[0]);
		$this->assertTrue(str_contains($lines[1], 'Pièce du 02/06/2026'), 'le fournisseur la sienne : '.$lines[1]);

		// Deux pièces, chacune à sa date : la ligne dit les deux d'un seul tenant
		$this->updateLine($this->getLines($hash)->first(), ['document' => 'F-7']);
		$this->updateLine($this->getLines($hash)->last(), ['document' => 'F-8']);

		$lines = $this->readTable($this->open($this->getLines($hash)->first()));

		$this->assertTrue(str_contains($lines[0], 'Pièce F-7 du 01/06/2026'), 'la pièce et sa date : '.$lines[0]);
		$this->assertTrue(str_contains($lines[1], 'Pièce F-8 du 02/06/2026'), 'sur chaque ligne : '.$lines[1]);
		$this->assertFalse(str_contains($lines[0], 'Pièce du'), 'le mot une seule fois');

	}

	public function testTheThirdPartyOfOneLineIsCorrectedOnIt(): void {

		$eThirdParty = $this->createThirdParty('Moulin');

		$hash = $this->createGroup([['607', 100.0], ['401', -100.0, NULL, NULL, ['thirdParty' => $eThirdParty['id']]]]);
		$eOperationSupplier = $this->getLines($hash)->last();

		$path = $this->open($this->getLines($hash)->first());

		$this->assertEquals($eThirdParty['name'], $this->readRow($path, 'Tiers'), 'le tiers se lit en tête');
		$this->assertEquals([['thirdParty', $eOperationSupplier['id']]], $this->getQuickProperties($path), 'et se corrige sur sa ligne');
		$this->assertFalse(in_array('thirdParty', $this->getCommonProperties($path), TRUE), 'jamais sur toutes');
		$this->assertTrue($this->isChangedRefused($this->post([$hash], 'thirdParty', (string)$eThirdParty['id'])), 'l\'envoi pour toutes les lignes est refusé');
		$this->assertEquals([[NULL], [$eThirdParty['id']]], $this->readLines($hash, ['thirdParty']), 'la ligne de charge reste sans tiers');

	}

	/** Deux tiers, ou un compte de client sans tiers à côté d'un autre qui en a un : chaque ligne a le sien. */
	public function testEachLineSaysItsThirdParty(): void {

		$eThirdParty = $this->createThirdParty('Moulin');
		$eThirdPartyOther = $this->createThirdParty('Cantine');

		$hash = $this->createGroup([['411', 60.0, NULL, NULL, ['thirdParty' => $eThirdParty['id']]], ['411', 40.0, NULL, NULL, ['thirdParty' => $eThirdPartyOther['id']]], ['706', -100.0]]);
		[$first, $second] = $this->getLines($hash)->getIds();
		$path = $this->open($this->getLines($hash)->first());

		$this->assertEquals('Plusieurs tiers', $this->readRow($path, 'Tiers'), 'deux tiers');
		$this->assertEquals([['thirdParty', $first], ['thirdParty', $second]], $this->getQuickProperties($path), 'chacun sur sa ligne');

		$hash = $this->createGroup([['411', 60.0, NULL, NULL, ['thirdParty' => $eThirdParty['id']]], ['411', 40.0], ['706', -100.0]]);
		[$first, $second] = $this->getLines($hash)->getIds();
		$path = $this->open($this->getLines($hash)->first());

		$this->assertEquals(NULL, $this->readRow($path, 'Tiers'), 'un client sans tiers : la tête n\'en prête aucun');
		$this->assertTrue(in_array(['thirdParty', $second], $this->getQuickProperties($path), TRUE), 'et la ligne propose le sien');

	}

	/** Les lignes d'un à-nouveau corrigent le libellé et le tiers qu'elles disent, et laissent à la tête la pièce commune. */
	public function testAnOpeningIsCorrectedLineByLine(): void {

		foreach(['calculé' => JournalSetting::HASH_LETTER_RETAINED, 'saisi' => JournalSetting::HASH_LETTER_WRITE] as $case => $hashLetter) {

			$hash = $this->createOpening(3, $hashLetter);
			$path = $this->open($this->getLines($hash)->first());

			$this->assertEquals('Non renseigné', $this->readRow($path, 'Tiers'), $case.' : la tête ne propose pas de tiers');
			$this->assertFalse(in_array('thirdParty', $this->getCommonProperties($path), TRUE), $case.' : ni sur toutes les lignes');

			$eOperationSupplier = $this->getLines($hash)->find(fn(Operation $eOperation) => $eOperation['accountNumber'] === '401', limit: 1);
			$propertiesSupplier = array_column(array_filter($this->getQuickProperties($path), fn(array $quick) => $quick[1] === $eOperationSupplier['id']), 0);

			$this->assertEquals(['description', 'thirdParty'], $propertiesSupplier, $case.' : la ligne du fournisseur');
			$this->assertEquals('PIECE', $this->readRow($path, 'Pièce'), $case.' : la tête dit la pièce');
			$this->assertFalse(str_contains(implode(' ', $this->readTable($path)), 'PIECE'), $case.' : aucune ligne ne la répète');

			// Un libellé commun se lit lui aussi en tête seule
			foreach($this->getLines($hash) as $eOperation) {
				$this->updateLine($eOperation, ['description' => 'Report commun']);
			}

			$this->assertFalse(str_contains(implode(' ', $this->readTable($this->open($eOperationSupplier))), 'Report commun'), $case.' : ni le libellé commun');

		}

	}

	/** Un à-nouveau d'une seule ligne n'a pas de menu de ligne : la tête corrige son libellé et sa pièce, la ligne son tiers. */
	public function testAnOpeningOfOneLineCorrectsItsThirdParty(): void {

		$eThirdParty = $this->createThirdParty('Moulin');
		$eThirdPartyOther = $this->createThirdParty('Cantine');

		foreach(['calculé' => JournalSetting::HASH_LETTER_RETAINED, 'saisi' => JournalSetting::HASH_LETTER_WRITE] as $case => $hashLetter) {

			$hash = $this->createGroup([['401', -100.0, JournalCodeLib::getForBilan()->first(), $this->eFinancialYear['startDate'], ['thirdParty' => $eThirdParty['id']]]], $hashLetter);
			$eOperation = $this->getLines($hash)->first();
			$this->updateLine($eOperation, ['isOpening' => TRUE]);

			$path = $this->open($eOperation);

			$this->assertEquals([['description', $eOperation['id']], ['document', $eOperation['id']], ['thirdParty', $eOperation['id']]], $this->getQuickProperties($path), $case.' : chaque correction une fois');
			$this->assertTrue(str_contains($this->readTable($path)[0], $eThirdParty['name']), $case.' : la ligne dit son tiers');

			$this->assertTrue($this->postQuick($eOperation['id'], 'thirdParty', (string)$eThirdPartyOther['id']) instanceof \ReloadLayerAction, $case.' : le tiers s\'enregistre');
			$this->assertEquals([[$eThirdPartyOther['id']]], $this->readLines($hash, ['thirdParty']), $case.' : relu en base');

			$this->updateLine($eOperation, ['thirdParty' => NULL]);
			$this->assertEquals(1, count(array_filter($this->getQuickProperties($this->open($eOperation)), fn(array $quick) => $quick[0] === 'thirdParty')), $case.' : sans tiers, un seul bouton pour le choisir');

		}

	}

	/** Une valeur commune à toutes les lignes se corrige sur une seule, par le menu de son compte. */
	public function testTheMenuCorrectsOneLineAlone(): void {

		$eThirdParty = $this->createThirdParty('Moulin');
		$eThirdPartyOther = $this->createThirdParty('Cantine');
		$values = ['thirdParty' => $eThirdParty['id']];

		// Le livre des recettes garde sa fiche, sans ce menu, et la même correction
		$this->eachRegime(function(string $accountingMode, bool $hasVat) use ($eThirdParty, $eThirdPartyOther, $values) {

			$this->setRegime($accountingMode, $hasVat);

			$case = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie').' : ';
			$hash = $this->createGroup([['607', 100.0, NULL, NULL, $values], ['44566', 20.0, NULL, NULL, $values], ['401', -120.0, NULL, NULL, $values]]);
			$ids = $this->getLines($hash)->getIds();
			$path = $this->open($this->getLines($hash)->first());

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {

				$expected = [];

				foreach($ids as $id) {
					array_push($expected, ['description', $id], ['document', $id], ['thirdParty', $id]);
				}

				$this->assertEquals($expected, $this->getQuickProperties($path, TRUE), $case.'trois corrections par ligne, celle de TVA comprise');
				$this->assertEquals([], $this->getQuickProperties($path), $case.'aucune hors des menus');
				$this->assertEquals(array_fill(0, 3, 'Voir la page du tiers'), $this->findLinks($path, '/thirdParty/:view'), $case.'chaque menu mène à la page du tiers, dont le nom ouvre la correction');

			} else {
				$this->assertEquals([], $this->getQuickProperties($path, TRUE), $case.'aucun menu de ligne');
			}

			foreach(['description' => 'TVA du moulin', 'document' => 'FA-2', 'thirdParty' => (string)$eThirdPartyOther['id']] as $property => $value) {
				$thrown = $this->postQuick($ids[1], $property, $value);
				$this->assertTrue($thrown instanceof \ReloadLayerAction, $case.$property.' s\'enregistre ('.$this->describeThrown($thrown).')');
			}

			$this->assertEquals([
				['Groupe posé par le test', 'PIECE', $eThirdParty['id']],
				['TVA du moulin', 'FA-2', $eThirdPartyOther['id']],
				['Groupe posé par le test', 'PIECE', $eThirdParty['id']],
			], $this->readLines($hash, ['description', 'document', 'thirdParty']), $case.'la ligne de TVA seule a changé');

		});

	}

	/** Un à-nouveau repris ne se modifie pas en entier : chacune de ses lignes se corrige, celle de banque sans tiers comprise. */
	public function testTheMenuCorrectsAnOpening(): void {

		$hash = $this->createOpening(3);
		$path = $this->open($this->getLines($hash)->first());

		$this->assertEquals(9, count($this->getQuickProperties($path, TRUE)), 'trois corrections pour chacune des trois lignes');

		$eThirdParty = $this->createThirdParty('Banque');
		$id = $this->getLines($hash)->first()['id'];

		$this->assertTrue($this->postQuick($id, 'thirdParty', (string)$eThirdParty['id']) instanceof \ReloadLayerAction, 'la ligne de banque reçoit un tiers');
		$this->assertEquals([[$eThirdParty['id']], [NULL], [NULL]], $this->readLines($hash, ['thirdParty']), 'elle seule');

	}

	/** Une ligne de banque liée à son opération bancaire se corrige comme les autres. */
	public function testTheMenuCorrectsALinkedBankLine(): void {

		$hash = $this->createGroup([['607', 100.0], ['512', -100.0]]);
		$eOperationBank = $this->getLines($hash)->last();
		$this->linkCashflow($eOperationBank, 100.0);

		$quick = array_filter($this->getQuickProperties($this->open($eOperationBank), TRUE), fn(array $quick) => $quick[1] === $eOperationBank['id']);

		$this->assertEquals(['description', 'document', 'thirdParty'], array_column($quick, 0), 'les trois corrections');

	}

	/** Validée, l'écriture ne se corrige plus : le menu perd ses entrées, et l'envoi est refusé. */
	public function testAFrozenEntryHasNoLineCorrection(): void {

		$eThirdParty = $this->createThirdParty('Moulin');
		$hash = $this->createGroup([['607', 100.0], ['401', -100.0, NULL, NULL, ['thirdParty' => $eThirdParty['id']]]]);
		$eOperation = $this->getLines($hash)->last();

		$this->assertEquals(6, count($this->getQuickProperties($this->open($eOperation), TRUE)), 'modifiable, les deux lignes ont leurs corrections');

		$this->updateLine($eOperation, ['number' => 990002]);
		$this->updateLine($this->getLines($hash)->first(), ['number' => 990002]);

		$path = $this->open($eOperation);

		$this->assertEquals([], $this->getQuickProperties($path, TRUE), 'validée, aucune');
		$this->assertFalse(str_contains(implode(' ', $this->readTable($path)), 'de la ligne'), 'et le menu n\'en écrit pas le nom');
		$this->assertEquals([$eThirdParty['name']], $this->findLinks($path, '/thirdParty/:view'), 'le nom du tiers mène à sa page, le menu ne le répète pas');
		$this->assertTrue($this->postQuick($eOperation['id'], 'description', 'Imposé') instanceof \NotExpectedAction, 'l\'envoi est refusé');
		$this->assertEquals([['Groupe posé par le test'], ['Groupe posé par le test']], $this->readLines($hash, ['description']), 'rien n\'est écrit');

	}

	/** Une vente rapprochée porte sa facture sur une ligne, et le libellé du virement sur celle de banque. */
	public function testEachLineLeadsToTheSale(): void {

		$hash = $this->createGroup([
			['411', -100.0, NULL, NULL, ['document' => 'Facture FA-88']],
			['512', 100.0, NULL, NULL, ['document' => 'VIREMENT']],
		]);

		$eSale = $this->createSalePaid($hash);
		$url = \selling\SaleUi::url($eSale);

		$path = $this->open($this->getLines($hash)->first());

		$this->assertEquals('Plusieurs pièces', $this->readRow($path, 'Pièce'), 'la tête n\'en dit aucune');
		$this->assertEquals(['Facture FA-88', 'VIREMENT'], $this->readTexts($path, '//table/tbody/tr//a[@href="'.$url.'"]'), 'chaque ligne mène à la vente par sa pièce');
		$this->assertEquals(['description', 'thirdParty'], array_values(array_unique(array_column($this->getQuickProperties($path, TRUE), 0))), 'une pièce qui mène à la vente ne se corrige pas');

		$this->updateLine($this->getLines($hash)->last(), ['document' => 'Facture FA-88']);

		$path = $this->open($this->getLines($hash)->first());

		$this->assertEquals('Facture FA-88', $this->readRow($path, 'Pièce'), 'la même partout, elle se lit en tête');
		$this->assertEquals(['Facture FA-88'], $this->readTexts($path, '//li//a[@href="'.$url.'"]'), 'et y mène à la vente');
		$this->assertEquals([], $this->readTexts($path, '//table/tbody/tr//a[@href="'.$url.'"]'), 'aucune ligne ne la répète');

	}

	/** Une ligne ajoutée plus tard, ou par une autre personne : la tête ne prête pas à toutes la date de la première. */
	public function testTheHeadSaysWhoCreatedOnlyWhenShared(): void {

		$hash = $this->createGroup([['607', 100.0], ['401', -100.0]]);
		$eUser = $this->getUser();
		$eUserOther = \user\User::model()->select(['id', 'firstName', 'lastName'])->whereEmail('decor.f1.observateur@example.org')->get();
		$eOperationFirst = $this->getLines($hash)->first();
		$eOperationLast = $this->getLines($hash)->last();

		$first = 'le 10/06/2026 à 09:15 par '.$eUser->getName();

		$this->updateLine($eOperationFirst, ['createdAt' => '2026-06-10 09:15:02', 'createdBy' => $eUser]);

		$cases = [
			'même minute' => ['2026-06-10 09:15:41', $eUser, $first, NULL],
			'autre date' => ['2026-06-12 14:30:00', $eUser, 'Plusieurs dates', 'le 12/06/2026 à 14:30 par '.$eUser->getName()],
			'autre personne' => ['2026-06-10 09:15:02', $eUserOther, 'Plusieurs personnes', 'le 10/06/2026 à 09:15 par '.$eUserOther->getName()],
			'les deux' => ['2026-06-12 14:30:00', $eUserOther, 'Plusieurs dates et plusieurs personnes', 'le 12/06/2026 à 14:30 par '.$eUserOther->getName()],
		];

		foreach($cases as $case => [$createdAt, $eUserLast, $head, $last]) {

			$this->updateLine($eOperationLast, ['createdAt' => $createdAt, 'createdBy' => $eUserLast]);

			$path = $this->open($eOperationFirst);
			$lines = $this->readTable($path);

			$this->assertEquals($head, $this->readRow($path, 'Créée'), $case.' : la tête');

			if($last === NULL) {
				$this->assertFalse(str_contains($lines[0].$lines[1], 'Créée'), $case.' : les lignes ne la répètent pas');
			} else {
				$this->assertTrue(str_contains($lines[0], 'Créée '.$first), $case.' : la première ligne, '.$lines[0]);
				$this->assertTrue(str_contains($lines[1], 'Créée '.$last), $case.' : la seconde, '.$lines[1]);
			}

		}

	}

	/** Une charge rattachée en partie à une fiche, puis à deux. */
	public function testAChargePartlyAttachedKeepsItsGestures(): void {

		$hash = $this->createGroup([['606', 100.0], ['401', -100.0]]);
		$eOperation = $this->getLines($hash)->first();

		$this->assertEquals([], $this->findLinks($this->open($eOperation), '/asset/:attach'), 'sans fiche, une charge n\'en attend pas');

		$this->attachAsset($eOperation, 40.0);

		$path = $this->open($eOperation);
		$line = $this->readTable($path)[0];

		$this->assertEquals(['Rattacher à une fiche'], $this->findLinks($path, '/asset/:attach'), 'le reste se rattache');
		$this->assertTrue(str_contains($line, 'Compte '.\account\AccountLabelLib::pad('2154')), 'le compte de la fiche, qui n\'est pas celui de la ligne : '.$line);
		$this->assertTrue(str_contains($line, '40,00 € rattachés sur 100,00 €'), 'la part rattachée');
		$this->assertFalse(str_contains($line, 'au total'), 'une seule fiche : pas de total');

		$this->attachAsset($eOperation, 25.0);

		$this->assertTrue(str_contains($this->readTable($this->open($eOperation))[0], '65,00 € rattachés au total'), 'deux fiches : leur total');

		$hash = $this->createGroup([['2154', 100.0], ['404', -100.0]]);
		$this->attachAsset($this->getLines($hash)->first());

		$path = $this->open($this->getLines($hash)->first());

		$this->assertEquals(1, substr_count($this->readTable($path)[0], 'Compte '.\account\AccountLabelLib::pad('2154')), 'le même compte se lit dans le menu, et ne se répète pas sous la fiche');
		$this->assertEquals([], $this->findLinks($path, '/asset/:attach'), 'rattachée en entier, elle n\'attend plus rien');

	}

	/** Une opération bancaire se supprime avec son écriture : le geste part d'elle, depuis n'importe quelle ligne. */
	public function testTheDeletionStartsFromTheBankLine(): void {

		$hash = $this->createGroup([['607', 100.0], ['512', -100.0]]);
		$this->linkCashflow($this->getLines($hash)->last(), 100.0);

		$cashflow = (string)OperationCashflow::model()->select('cashflow')->whereHash($hash)->get()['cashflow']['id'];

		foreach($this->getLines($hash) as $eOperation) {

			$path = $this->open($eOperation);

			$this->assertEquals([$cashflow], $this->findIds($path, '/bank/cashflow:deAllocate'), $eOperation['accountNumber'].' : la suppression de l\'opération bancaire');
			$this->assertEquals([], $this->findLinks($path, '/journal/operation:delete'), $eOperation['accountNumber'].' : jamais celle de l\'écriture seule');

		}

	}

	/** Chaque route de la fiche, sous chaque niveau de droit de la comptabilité. */
	public function testEachRouteUnderEachRole(): void {

		$eAccount = $this->createThirdParty('Moulin');
		$eUser = $this->getUser();

		$cases = [
			\structure\Role::DENIED => ['fiche' => FALSE, 'écrit' => FALSE],
			\structure\Role::LIMITED => ['fiche' => TRUE, 'écrit' => FALSE],
			\structure\Role::FULL => ['fiche' => TRUE, 'écrit' => TRUE],
		];

		foreach($cases as $role => ['fiche' => $isRead, 'écrit' => $isWritten]) {

			$hash = $this->createGroup([['607', 100.0], ['401', -100.0]]);
			$before = $this->readLines($hash, ['description', 'document', 'thirdParty', 'updatedAt']);
			$eOperation = $this->getLines($hash)->first();

			$this->setMembers($eUser, [self::STRUCTURE => $role]);

			try {

				$this->assertEquals($isRead, $this->replayPage('journal/operation', '/journal/operation/', 'GET', $eUser, ['id' => (string)$eOperation['id'], 'financialYear' => (string)$this->eFinancialYear['id'], 'structure' => (string)self::STRUCTURE]) instanceof \ViewAction, $role.' : la fiche');
				$this->assertEquals($isWritten, $this->openPanel($hash, ['description']) instanceof \ViewAction, $role.' : le panneau de la tête');
				$this->assertEquals($isWritten, $this->post([$hash], 'description', 'Par la tête') instanceof \ReloadAction, $role.' : l\'envoi de la tête');
				$this->assertEquals($isWritten, $this->postQuick($eOperation['id'], 'document', 'FA-3') instanceof \ReloadLayerAction, $role.' : l\'envoi d\'une ligne');
				$this->assertEquals($isWritten, $this->postQuick($eOperation['id'], 'thirdParty', (string)$eAccount['id']) instanceof \ReloadLayerAction, $role.' : le tiers d\'une ligne');

			} finally {
				\structure\MemberLib::clearCache();
			}

			$after = $this->readLines($hash, ['description', 'document', 'thirdParty', 'updatedAt']);

			if($isWritten) {
				$this->assertEquals([['Par la tête', 'FA-3', $eAccount['id']], ['Par la tête', 'PIECE', NULL]], array_map(fn(array $line) => array_slice($line, 0, 3), $after), $role.' : les trois envois en base');
			} else {
				$this->assertEquals($before, $after, $role.' : la base n\'a pas bougé');
			}

		}

	}

	/** « Modifier » recrée les lignes : la valeur changée sur une seule est relue en base, et la fiche la dit. */
	public function testModifySentIsReadBack(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$case = $hasVat ? 'assujettie : ' : 'non assujettie : ';
			$hash = $this->createGroup([['108', 100.0], ['401', -100.0]]);

			$this->assertEquals(1, count($this->findLinks($this->open($this->getLines($hash)->first()), '/journal/operation:update')), $case.'« Modifier » est offert');

			$input = ['hash' => $hash, 'financialYear' => (string)$this->eFinancialYear['id'], 'structure' => (string)self::STRUCTURE];

			foreach(OperationLib::getByHash($hash) as $eOperation) {

				$input['journalCode'] = (string)$eOperation['journalCode']['id'];
				$input['vatValue'][] = '0';
				$input['vatRate'][] = '0';
				$input['vatRule'][] = Operation::VAT_HC;
				$input['thirdParty'][] = '';

				foreach(['id', 'date', 'accountNumber', 'accountLabel', 'description', 'document', 'type', 'amount'] as $property) {
					$input[$property][] = (string)$eOperation[$property];
				}

			}

			$input['description'][1] = 'Avance du moulin';

			$thrown = $this->replayPage('journal/operation', 'doUpdate', 'POST', $this->getUser(), $input);

			$this->assertFalse($thrown instanceof \FailAction, $case.'l\'envoi passe ('.$this->describeThrown($thrown).')');

			$cOperation = Operation::model()
				->select(['id', 'accountNumber', 'type', 'amount', 'description', 'document'])
				->whereFinancialYear($this->eFinancialYear)
				->sort(['accountNumber' => SORT_ASC])
				->getCollection();

			$this->assertEquals([
				['108', Operation::DEBIT, 100.0, 'Groupe posé par le test', 'PIECE'],
				['401', Operation::CREDIT, 100.0, 'Avance du moulin', 'PIECE'],
			], $cOperation->makeArray(fn(Operation $eOperation) => [$eOperation['accountNumber'], $eOperation['type'], $eOperation['amount'], $eOperation['description'], $eOperation['document']]), $case.'les deux lignes en base');

			$path = $this->open($cOperation->first());

			$this->assertEquals('Plusieurs libellés', $this->readRow($path, 'Libellé'), $case.'la fiche dit deux libellés');
			$this->assertTrue(str_contains(implode(' ', $this->readTable($path)), 'Avance du moulin'), $case.'et celui de la ligne');

			Operation::model()->whereFinancialYear($this->eFinancialYear)->delete();

		}

	}

	public function testSeveralDatesAreSaidOnTheLines(): void {

		$hash = $this->createGroup([
			['607', 100.0, NULL, '2026-06-20'],
			['401', -100.0, NULL, '2026-06-12'],
		]);

		$this->updateLine($this->getLines($hash)->first(), ['occurredAt' => '2026-06-10']);
		$this->updateLine($this->getLines($hash)->last(), ['occurredAt' => '2026-06-11']);

		$path = $this->open($this->getLines($hash)->first());

		$this->assertEquals('Plusieurs dates Plusieurs dates de survenance', $this->readRow($path, 'Date'), 'la tête');

		$lines = $this->readTable($path);

		$this->assertTrue(str_contains($lines[0], '20/06/2026') and str_contains($lines[0], '10/06/2026'), 'la charge a ses deux dates : '.$lines[0]);
		$this->assertTrue(str_contains($lines[1], '12/06/2026') and str_contains($lines[1], '11/06/2026'), 'le fournisseur a les siennes : '.$lines[1]);
		$this->assertEquals(['Valider les écritures jusqu\'au 12/06/2026'], $this->findLinks($path, '/journal/operation:lock'), 'la validation dit la première date');
		$this->assertEquals([(string)$this->getLines($hash)->last()['id']], $this->findIds($path, '/journal/operation:lock'), 'et part de la ligne qui la porte');

	}

	/** Une ligne fige l'écriture ou fonde une fiche : les gestes se retirent, depuis l'autre ligne aussi. */
	public function testAGestureIsJudgedOnEveryLine(): void {

		$gestures = ['/journal/operation:update', '/journal/operation:delete', '/journal/operation:lock'];
		$hash = $this->createGroup([['607', 100.0], ['401', -100.0]]);

		foreach($gestures as $gesture) {
			$this->assertEquals(1, count($this->findLinks($this->open($this->getLines($hash)->first()), $gesture)), 'offert : '.$gesture);
		}

		$this->assertEquals(['operation'], $this->findOrigins($this->open($this->getLines($hash)->first())), 'la suppression dit d\'où elle part');

		$this->updateLine($this->getLines($hash)->last(), ['number' => 990001]);

		$path = $this->open($this->getLines($hash)->first());

		foreach($gestures as $gesture) {
			$this->assertEquals([], $this->findLinks($path, $gesture), 'retiré : '.$gesture);
		}

		$this->assertEquals([], $this->getCommonProperties($path), 'la tête n\'ouvre rien');
		$this->assertTrue($this->post([$hash], 'description', 'Imposé') instanceof \NotExpectedAction, 'l\'envoi est refusé');

		$hash = $this->createGroup([['2154', 100.0], ['404', -100.0]]);
		$this->attachAsset($this->getLines($hash)->first());

		$path = $this->open($this->getLines($hash)->last());

		$this->assertEquals([], $this->findLinks($path, '/journal/operation:delete'), 'une ligne fonde une fiche : pas de suppression depuis l\'autre');
		$this->assertTrue(str_contains($this->readTable($path)[0], 'Laveuse'), 'la fiche se lit sous sa ligne');
		$this->assertFalse(str_contains($this->readTable($path)[1], 'Laveuse'), 'et sous aucune autre');

	}

	/** Une écriture réglée par deux opérations bancaires ne se corrige pas d'un bloc : chaque contrepartie est la sienne. */
	public function testAnEntryOfTwoCashflowsIsNotCorrectedAsAWhole(): void {

		$hash = $this->createGroup([['607', 100.0], ['512', -60.0], ['512', -40.0]]);
		$eOperationFirst = $this->getLines($hash)->find(fn(Operation $eOperation) => $eOperation['accountNumber'] === '512', limit: 1);
		$eOperationSecond = $this->getLines($hash)->last();

		$this->linkCashflow($eOperationFirst, 60.0);
		$this->assertTrue(in_array('description', $this->getCommonProperties($this->open($eOperationFirst)), TRUE), 'une seule opération : la tête ouvre le libellé');

		$this->linkCashflow($eOperationSecond, 40.0);
		$path = $this->open($eOperationFirst);

		$this->assertEquals([], $this->getCommonProperties($path), 'deux opérations : la tête n\'ouvre rien');
		$this->assertEquals(2, substr_count((string)$this->readRow($path, 'Opérations bancaires'), 'débit'), 'les deux opérations se lisent en tête');
		$this->assertTrue($this->isChangedRefused($this->post([$hash], 'description', 'Imposé')), 'l\'envoi est refusé');

	}

	public function testAGapReplacesTheTotal(): void {

		$hash = $this->createGroup([['607', 100.0], ['401', -88.0]]);
		$path = $this->open($this->getLines($hash)->first());

		$this->assertEquals(NULL, $this->readRow($path, 'Total'), 'la tête n\'a pas de total');
		$this->assertTrue(str_contains($this->normalize($path->query('//table')->item(0)->textContent), '12,00 € d\'écart entre débit et crédit'), 'l\'écart se lit au pied des lignes');

	}

	/** La personne regarde un autre exercice, au livre des recettes, quand elle ouvre l'écriture. */
	public function testTheYearOfTheEntryDecidesTheSheet(): void {

		$hash = $this->createGroup([['607', 100.0], ['401', -100.0]]);
		$eOperation = $this->getLines($hash)->first();

		$this->assertEquals('Lignes 2', $this->readTitle($this->open($eOperation)), 'en partie double');

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$path = $this->open($eOperation);

		$this->assertEquals(NULL, $this->readTitle($path), 'le livre des recettes garde sa fiche');
		$this->assertEquals(NULL, $this->readRow($path, 'Total'), 'sans total');

	}

	/** Un numéro peut manquer au plan de l'exercice, ou à la ligne : la fiche s'ouvre sans avertissement, le compte de la ligne reste. */
	public function testAnAccountOutsideThePlanKeepsItsNumber(): void {

		$cAccount = \account\AccountLib::deferred(\structure\Structure::getConnected(), $this->eFinancialYear);

		if(
			$this->assertDecorPresent($cAccount->offsetExists('6068') and $cAccount->offsetExists('60689') === FALSE, 'le 6068 au plan, sans 60689') === FALSE or
			$this->assertDecorPresent($cAccount->offsetExists('9') === FALSE and $cAccount->offsetExists('99') === FALSE, 'aucun compte de classe 9 au plan') === FALSE
		) {
			return;
		}

		$hash = $this->createGroup([['607', 100.0], ['607', 20.0], ['401', -120.0]]);
		$cOperation = $this->getLines($hash);
		$eOperationParent = $cOperation->first();
		$eOperationAlone = $cOperation->find(fn(Operation $eOperation) => $eOperation['id'] > $eOperationParent['id'], limit: 1);

		// Sans le Lib, qui refuse un compte absent du plan : une reprise ou un changement de plan le laisse sur la ligne
		$this->updateLine($eOperationParent, ['accountNumber' => '60689', 'accountLabel' => '60689000', 'description' => 'Paille']);
		$this->updateLine($eOperationAlone, ['accountNumber' => '99', 'accountLabel' => '99000000', 'description' => 'Reprise']);

		// La colonne admet une ligne sans numéro, que seul son `accountLabel` situe
		$eOperationEmpty = $cOperation->last();
		$this->updateLine($eOperationEmpty, ['accountNumber' => NULL, 'description' => 'Dette']);

		$parent = $this->normalize($cAccount['6068']['description']);
		$supplier = $this->normalize($cAccount['401']['description']);

		foreach([$eOperationParent, $eOperationAlone, $eOperationEmpty] as $eOperation) {

			$warnings = [];
			$path = $this->catchWarnings(fn() => $this->open($eOperation), $warnings);

			$this->assertEquals([], $warnings, 'en partie double, aucun avertissement');
			$this->assertEquals('120,00 €', $this->readRow($path, 'Total'), 'la tête se lit');

			$lines = $this->readTable($path);

			$this->assertTrue(str_contains($lines[0], '60689000') and str_contains($lines[0], $parent), 'le numéro reste, le nom est celui du compte parent ('.$lines[0].')');
			$this->assertTrue(str_contains($lines[1], '99000000') and str_contains($lines[1], 'Reprise'), 'sans parent, le libellé remplace le nom ('.$lines[1].')');
			$this->assertTrue(str_contains($lines[2], '40100000') and str_contains($lines[2], $supplier), 'sans numéro, le compte se lit sur la ligne ('.$lines[2].')');

		}

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		foreach([[$eOperationParent, '60689000'], [$eOperationEmpty, '40100000']] as [$eOperation, $accountLabel]) {

			$warnings = [];
			$path = $this->catchWarnings(fn() => $this->open($eOperation), $warnings);

			$this->assertEquals([], $warnings, 'au livre des recettes non plus, '.$accountLabel);
			$this->assertTrue(str_contains($this->readText($path->document->documentElement), $accountLabel), 'où le compte reste aussi, '.$accountLabel);

		}

	}

	/** Qui consulte la comptabilité sans la tenir lit la même fiche, sans un geste. */
	public function testAReaderHasNoGesture(): void {

		$hash = $this->createGroup([['2154', 100.0], ['404', -100.0]]);
		$this->attachAsset($this->getLines($hash)->first());

		$this->assertEquals(1, $this->countUnattach($this->open($this->getLines($hash)->first())), 'qui la tient dissocie la fiche');

		$eUser = $this->getUser();

		$this->setMembers($eUser, [self::STRUCTURE => \structure\Role::LIMITED]);

		try {

			$path = $this->open($this->getLines($hash)->first());

			$this->assertEquals('100,00 €', $this->readRow($path, 'Total'), 'la fiche s\'ouvre');
			$this->assertEquals('Non renseigné', $this->readRow($path, 'Tiers'), 'sans proposer de tiers');
			$this->assertEquals([[], []], [$this->getCommonProperties($path), $this->getQuickProperties($path)], 'rien ne se corrige');
			$this->assertEquals([], $this->getQuickProperties($path, TRUE), 'pas même par le menu d\'un compte');
			$this->assertTrue(str_contains($this->readTable($path)[0], 'Laveuse'), 'la fiche d\'immobilisation se lit');
			$this->assertEquals(0, $this->countUnattach($path), 'sans se dissocier');
			$this->assertEquals([], $this->findLinks($path, '/journal/operation:delete'), 'rien ne se supprime');

		} finally {
			\structure\MemberLib::clearCache();
		}

	}

	/** L'à-nouveau d'un exercice, une ligne de capital face à des fournisseurs, chacune avec son libellé. */
	private function createOpening(int $count, string $hashLetter = JournalSetting::HASH_LETTER_RETAINED): string {

		$eJournalCode = JournalCodeLib::getForBilan()->first();
		$date = $this->eFinancialYear['startDate'];

		$lines = [['512', 10.0 * ($count - 1), $eJournalCode, $date, ['description' => 'Report de banque']]];

		for($position = 1; $position < $count; $position++) {
			$lines[] = ['401', -10.0, $eJournalCode, $date, ['description' => 'Report '.$position]];
		}

		$hash = $this->createGroup($lines, $hashLetter);

		// Sans le Lib, qui pose la marque à l'ouverture d'un exercice : le cas pose l'à-nouveau lui-même
		Operation::model()
			->whereHash($hash)
			->update(['isOpening' => TRUE]);

		return $hash;

	}

	private function createThirdParty(string $name): \thirdParty\ThirdParty {
		return HistoryFixtureTest::thirdParty($name.' '.uniqid());
	}

	private function attachAsset(Operation $eOperation, float $amount = 100.0): void {

		$eAsset = new \asset\Asset([
			'accountNumber' => '2154',
			'accountLabel' => \account\AccountLabelLib::pad('2154'),
			'value' => 100.0,
			'amortizableBase' => 100.0,
			'residualValue' => 0.0,
			'economicMode' => \asset\Asset::LINEAR,
			'economicDuration' => 60,
			'fiscalMode' => \asset\Asset::LINEAR,
			'fiscalDuration' => 60,
			'description' => 'Laveuse',
			'isExcess' => FALSE,
			'excessAmortization' => 0.0,
			'excessRecovery' => 0.0,
			'economicAmortization' => 0.0,
			'isGrant' => FALSE,
			'acquisitionVat' => TRUE,
			'acquisitionDate' => self::DATE,
			'startDate' => self::DATE,
			'endDate' => '2031-06-14',
			'status' => \asset\Asset::ONGOING,
			'createdBy' => $this->getUser(),
		]);

		// Sans build() : il contrôlerait les durées, les modes et le compte, ici fixés à des valeurs valides, et le cas ne lit que le lien
		\asset\Asset::model()->insert($eAsset);

		$eOperationAsset = new OperationAsset(['operation' => $eOperation, 'asset' => $eAsset, 'amount' => $amount, 'mode' => OperationAsset::MATCH]);
		OperationAsset::model()->insert($eOperationAsset);

	}

	/** Une vente dont le règlement porte l'écriture : seul ce lien est l'objet du cas. */
	private function createSalePaid(string $hash): \selling\Sale {

		$eSale = new \selling\Sale([
			'structure' => $this->eStructure,
			'profile' => \selling\Sale::SALE,
			'taxes' => \selling\Sale::INCLUDING,
			'type' => \selling\Customer::PRIVATE,
			'hasVat' => TRUE,
			'priceExcludingVat' => 100.0,
			'priceIncludingVat' => 100.0,
			'preparationStatus' => \selling\Sale::DELIVERED,
			'deliveredAt' => self::DATE,
		]);

		// Sans les Lib, qui demandent un client, des articles et un import en comptabilité
		\selling\Sale::model()->insert($eSale);

		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::SALE,
			'sale' => $eSale,
			'structure' => $this->eStructure,
			'amountIncludingVat' => 100.0,
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER),
			'methodName' => 'Virement bancaire',
			'status' => \payment\Payment::PAID,
			'paidAt' => self::DATE,
			'accountingHash' => $hash,
		]);

		\payment\Payment::model()->insert($ePayment);

		return $eSale;

	}

	private function linkCashflow(Operation $eOperation, float $amount): void {

		$eBankAccount = \bank\BankFixtureTest::createBankAccount();

		$eCashflow = new \bank\Cashflow([
			'date' => self::DATE,
			'type' => \bank\Cashflow::DEBIT,
			'amount' => -$amount,
			'memo' => 'PRELEVEMENT '.$amount,
			'account' => $eBankAccount,
			'import' => \bank\BankFixtureTest::createImport($eBankAccount),
			'status' => \bank\Cashflow::ALLOCATED,
		]);

		\bank\CashflowLib::create($eCashflow);

		OperationCashflowLib::create(new OperationCashflow([
			'operation' => $eOperation,
			'cashflow' => $eCashflow,
			'hash' => $eOperation['hash'],
		]));

	}

	/** Sans le Lib : une autre personne a écrit sur la ligne entre deux gestes. */
	private function updateLine(Operation $eOperation, array $values): void {

		Operation::model()
			->whereId($eOperation['id'])
			->update($values);

	}

	private function getLines(string $hash): \Collection {

		return Operation::model()
			->select(['id', 'hash', 'accountNumber'])
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/** Les valeurs de chaque ligne, un élément par son identifiant. */
	private function readLines(string $hash, array $properties): array {

		$lines = [];

		foreach(Operation::model()->select($properties)->whereHash($hash)->sort(['id' => SORT_ASC])->getCollection() as $eOperation) {
			$lines[] = array_map(fn(string $property) => ($eOperation[$property] instanceof \Element) ? ($eOperation[$property]->empty() ? NULL : $eOperation[$property]['id']) : $eOperation[$property], $properties);
		}

		return $lines;

	}

	private function open(Operation $eOperation): \DOMXPath {

		$eUser = $this->getUser();
		[$request, $name] = ['journal/operation', '/journal/operation/'];

		$thrown = $this->replayPage($request, $name, 'GET', $eUser, [
			'id' => (string)$eOperation['id'],
			'financialYear' => (string)$this->eFinancialYear['id'],
			'structure' => (string)self::STRUCTURE,
		]);

		if($this->assertTrue($thrown instanceof \ViewAction, 'la fiche s\'ouvre ('.$this->describeThrown($thrown).')') === FALSE) {
			return $this->getPath('<p></p>');
		}

		// La page a rendu la session : sans le compte, l'écran se dessinerait comme pour qui ne tient pas la comptabilité
		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		try {
			return $this->getPath($this->renderReplayed($thrown, $request, $name, title: TRUE));
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	/** Un avertissement ne lève rien : relevé ici, il ne passe pas inaperçu. */
	private function catchWarnings(\Closure $callback, array &$warnings): mixed {

		set_error_handler(function(int $code, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			return $callback();
		} finally {
			restore_error_handler();
		}

	}

	private function openPanel(string $hash, array $properties): \Throwable {

		return $this->replayPage('journal/operation', 'updatePropertyCollection', 'GET', $this->getUser(), [
			'structure' => (string)self::STRUCTURE,
			'financialYear' => (string)$this->eFinancialYear['id'],
			'ids' => [(string)$this->getLines($hash)->first()['id']],
			'property' => $properties,
			'common' => '1',
		]);

	}

	private function post(array $hashes, string $property, string $value, bool $isCommon = TRUE): \Throwable {

		$input = [
			'structure' => (string)self::STRUCTURE,
			'financialYear' => (string)$this->eFinancialYear['id'],
			'ids' => array_map(fn(string $hash) => (string)$this->getLines($hash)->first()['id'], $hashes),
			'property' => ($property === 'document') ? ['document', 'documentDate'] : [$property],
			$property => $value,
		];

		return $this->replayPage('journal/operation', 'doUpdateProperty', 'POST', $this->getUser(), $isCommon ? $input + ['common' => '1'] : $input);

	}

	/** Ce qu'envoie le champ ouvert sur une ligne. */
	private function postQuick(int $id, string $property, string $value): \Throwable {

		return $this->replayPage('/@module/journal/Operation/doQuick', NULL, 'POST', $this->getUser(), [
			'structure' => (string)self::STRUCTURE,
			'financialYear' => (string)$this->eFinancialYear['id'],
			'id' => (string)$id,
			'property' => $property,
			$property => $value,
		]);

	}

	private function isChangedRefused(\Throwable $thrown): bool {
		return ($thrown instanceof \FailAction and str_contains($this->describeThrown($thrown), 'changed'));
	}

	/** La valeur d'une rangée de la tête, NULL quand la rangée n'y est pas. */
	private function readRow(\DOMXPath $path, string $label): ?string {

		$node = $path->query('//li[div[1][normalize-space()="'.$label.'"]]/div[2]')->item(0);

		return ($node === NULL) ? NULL : $this->readText($node);

	}

	private function readTitle(\DOMXPath $path): ?string {

		$node = $path->query('//h3[starts-with(normalize-space(), "Lignes")]')->item(0);

		return ($node === NULL) ? NULL : $this->normalize($node->textContent);

	}

	private function readTable(\DOMXPath $path): array {
		return array_map(fn(\DOMNode $node) => $this->readText($node), iterator_to_array($path->query('//table/tbody/tr')));
	}

	/** Le texte de chaque morceau, un blanc entre deux : deux blocs qui se suivent ne se collent pas. */
	private function readText(\DOMNode $node): string {

		$texts = [];

		foreach(new \DOMXPath($node->ownerDocument)->query('.//text()', $node) as $text) {
			$texts[] = $text->textContent;
		}

		return $this->normalize(implode(' ', $texts));

	}

	private function normalize(string $text): string {
		return trim(preg_replace('/\s+/u', ' ', $text));
	}

	/** Les propriétés que la tête ouvre pour toutes les lignes. */
	private function getCommonProperties(\DOMXPath $path): array {

		$properties = [];

		foreach($path->query('//a[contains(@href, "common=1")]') as $link) {
			parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
			$properties[] = $query['property'][0];
		}

		return $properties;

	}

	/** Les corrections sur place, chacune avec la ligne qu'elle écrit : celles des valeurs affichées, ou celles des menus. */
	private function getQuickProperties(\DOMXPath $path, bool $isMenu = FALSE): array {

		$quick = [];

		foreach($path->query('//*[@post-property]['.($isMenu ? '' : 'not').'(contains(@class, "dropdown-item"))]') as $node) {
			$quick[] = [$node->getAttribute('post-property'), (int)$node->getAttribute('post-id')];
		}

		return $quick;

	}

	private function countUnattach(\DOMXPath $path): int {
		return $path->query('//a[contains(@data-ajax, "/asset/:unattach")]')->length;
	}

	private function readTexts(\DOMXPath $path, string $query): array {
		return array_map(fn(\DOMNode $node) => $this->normalize($node->textContent), iterator_to_array($path->query($query)));
	}

	private function findLinks(\DOMXPath $path, string $url): array {
		return array_map(fn(\DOMNode $node) => $this->normalize($node->textContent), iterator_to_array($path->query('//a[contains(@href, "'.$url.'") and contains(@href, "&id=")]')));
	}

	private function findIds(\DOMXPath $path, string $url): array {
		return $this->findArguments($path, $url, 'id');
	}

	private function findOrigins(\DOMXPath $path): array {
		return $this->findArguments($path, '/journal/operation:delete', 'origin');
	}

	private function findArguments(\DOMXPath $path, string $url, string $argument): array {

		$values = [];

		foreach($path->query('//a[contains(@href, "'.$url.'")]') as $link) {
			parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
			$values[] = $query[$argument] ?? NULL;
		}

		return $values;

	}

}
?>
