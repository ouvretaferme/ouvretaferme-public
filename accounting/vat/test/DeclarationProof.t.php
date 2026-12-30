<?php
namespace vat;

/**
 * Les factures citées par une première demande de remboursement de 3519 (R-86) : ce que la demande retient d'un
 * justificatif d'achat, la proposition des cinq plus fortes TVA de la période, le choix aligné sous verrou, et le
 * justificatif cité, qui ne se supprime plus tant que la demande le cite. La remise à zéro d'une déclaration se joue par
 * sa page (`vat/declaration:doReset`). La fiche du justificatif donne un lien vers la page de la déclaration quand cette
 * page s'ouvre sous l'exercice sélectionné. Sous l'exercice de la demande, la page en montre la période.
 *
 * Lancement : dev/test package=vat file=DeclarationProof
 */
class DeclarationProofTest extends \proof\ProofFixtureTest {

	public function testInvoiceNeedsTheFiveValues(): void {

		$this->connectAs(\structure\Role::FULL);

		$eProof = $this->depositInvoice('Garage Martin', '4412', '2026-08-02', 1200.0, [200.0]);

		$this->assertEquals([
			'thirdPartyName' => 'Garage Martin',
			'number' => '4412',
			'date' => '2026-08-02',
			'amount' => 1200.0,
			'vat' => 200.0,
		], array_diff_key(DeclarationProofLib::getInvoice($eProof), ['proof' => TRUE]), 'la facture retient les cinq valeurs, la TVA sommée par taux');

		$eProof = $this->depositInvoice('Garage Martin', '4413', '2026-08-02', 1200.0, [150.0, 50.25]);
		$this->assertEquals(200.25, DeclarationProofLib::getInvoice($eProof)['vat'], 'deux taux');

		foreach([
			'sans numéro' => fn(\proof\Proof $eProof) => $eProof['number'] = NULL,
			'sans fournisseur' => fn(\proof\Proof $eProof) => $eProof['thirdPartyName'] = NULL,
			'sans TVA' => fn(\proof\Proof $eProof) => $eProof['vatByRate'] = [],
			'avoir' => fn(\proof\Proof $eProof) => $eProof['vatByRate'] = [['rate' => 20.0, 'base' => -100.0, 'amount' => -20.0]],
			'vente' => fn(\proof\Proof $eProof) => $eProof['direction'] = \proof\Proof::OUT,
			'en dollars' => fn(\proof\Proof $eProof) => $eProof['currency'] = 'USD',
			'à la corbeille' => fn(\proof\Proof $eProof) => $eProof['status'] = \proof\Proof::DELETED,
			'autre document' => fn(\proof\Proof $eProof) => $eProof['nature'] = \proof\Proof::OTHER,
		] as $case => $change) {

			$eProofChanged = clone $eProof;
			$change($eProofChanged);

			$this->assertEquals(NULL, DeclarationProofLib::getInvoice($eProofChanged), $case.', le justificatif ne se retient pas');

		}

	}

	public function testSuggestsTheFiveHighestVatOfThePeriod(): void {

		$this->connectAs(\structure\Role::FULL);

		$proofIds = [];

		foreach([10.0, 60.0, 30.0, 50.0, 20.0, 40.0] as $position => $vat) {
			$proofIds[$vat] = $this->depositInvoice('Fournisseur '.$position, 'F-'.$position, '2026-12-1'.$position, $vat * 6, [$vat])['id'];
		}

		$this->depositInvoice('Fournisseur hors période', 'F-9', '2026-11-30', 6000.0, [1000.0]);

		// Sans build() : la nature se corrige par la fiche, et ce cas ne regarde que la proposition
		$eProofOther = $this->depositInvoice('Fournisseur du devis', 'D-1', '2026-12-15', 6000.0, [1000.0]);
		\proof\Proof::model()->update($eProofOther, ['nature' => \proof\Proof::OTHER]);

		$suggested = DeclarationProofLib::getSuggested(new Declaration(['from' => '2026-12-01', 'to' => '2026-12-31']));

		$this->assertEquals(
			[$proofIds[60.0], $proofIds[50.0], $proofIds[40.0], $proofIds[30.0], $proofIds[20.0]],
			array_map(fn(array $invoice) => $invoice['proof']['id'], $suggested),
			'les cinq plus fortes TVA de la période, de la plus forte à la plus faible'
		);

	}

	public function testSynchronizesTheChosenInvoices(): void {

		$this->connectAs(\structure\Role::FULL);

		$eDeclaration = $this->createDeclaration();

		$eProof1 = $this->depositInvoice('Garage Martin', '4412', '2026-08-02', 1200.0, [200.0]);
		$eProof2 = $this->depositInvoice('Coopérative du Pré', 'F-2026-118', '2026-12-14', 600.0, [100.0]);

		$fw = $this->synchronize($eDeclaration, [$eProof1['id'], $eProof2['id']]);

		$this->assertTrue($fw->ok(), 'deux factures choisies : '.json_encode($fw->get()));

		$proofIds = DeclarationProofLib::getByDeclaration($eDeclaration)->getKeys();
		sort($proofIds);

		$this->assertEquals([$eProof1['id'], $eProof2['id']], $proofIds, 'les deux lignes, par justificatif');

		// Sans build() : la correction d'un justificatif passe par son écran, et ce cas ne regarde que la valeur figée
		\proof\Proof::model()->update($eProof1, ['thirdPartyName' => 'Garage Martin et fils']);

		$this->assertEquals('Garage Martin', DeclarationProofLib::getByDeclaration($eDeclaration)[$eProof1['id']]['thirdPartyName'], 'la demande garde ce qu\'elle a déclaré');

		$fw = $this->synchronize($eDeclaration, [$eProof2['id']]);

		$this->assertTrue($fw->ok(), 'une facture retirée');
		$this->assertEquals([$eProof2['id']], DeclarationProofLib::getByDeclaration($eDeclaration)->getKeys(), 'la facture retirée ne se cite plus');

		$this->assertTrue($this->synchronize($eDeclaration, [])->has('DeclarationProof::proof.empty'), 'aucune facture');
		$this->assertTrue($this->synchronize($eDeclaration, [1, 2, 3, 4, 5, 6])->has('DeclarationProof::proof.maximum'), 'six factures');
		$this->assertTrue($this->synchronize($eDeclaration, [$eProof2['id'], 999999999])->has('DeclarationProof::proof.invoice'), 'un justificatif inconnu de la structure');

		$eProofSale = $this->depositInvoice('Client', 'V-1', '2026-12-14', 600.0, [100.0], \proof\Proof::OUT);
		$this->assertTrue($this->synchronize($eDeclaration, [$eProofSale['id']])->has('DeclarationProof::proof.invoice'), 'une facture de vente');

		// Sans build() : la nature se corrige par la fiche, et ce cas ne regarde que le choix refusé
		$eProofOther = $this->depositInvoice('Fournisseur du devis', 'D-1', '2026-12-14', 600.0, [100.0]);
		\proof\Proof::model()->update($eProofOther, ['nature' => \proof\Proof::OTHER]);
		$this->assertTrue($this->synchronize($eDeclaration, [$eProofOther['id']])->has('DeclarationProof::proof.invoice'), 'un autre document');

		$this->assertEquals([$eProof2['id']], DeclarationProofLib::getByDeclaration($eDeclaration)->getKeys(), 'un choix refusé laisse la demande telle quelle');

	}

	public function testNotFirstAnymoreForgetsTheInvoices(): void {

		$this->connectAs(\structure\Role::FULL);

		$eDeclaration = $this->createDeclaration();
		$eProof = $this->depositInvoice('Garage Martin', '4412', '2026-08-02', 1200.0, [200.0]);

		$this->synchronize($eDeclaration, [$eProof['id']]);

		// La demande ne s'enregistre qu'une fois la période de la déclaration finie (Declaration::acceptRefund())
		$this->setClock('2027-01-10 10:00:00');

		$eDeclaration['refundFirst'] = FALSE;
		$eDeclaration['refundAmount'] = 1000;
		$eDeclaration['refundMethod'] = Declaration::IMPUTATION;

		DeclarationLib::updateRefund($eDeclaration, ['refundFirst', 'refundMethod', 'refundAmount']);

		$this->assertTrue(DeclarationProofLib::getByDeclaration($eDeclaration)->empty(), 'une demande qui n\'est plus la première ne cite plus de facture');
		$this->assertTrue($this->reload($eProof)->acceptDelete(), 'et le justificatif se supprime de nouveau');

	}

	public function testDeclaredProofIsNotDeleted(): void {

		$this->connectAs(\structure\Role::FULL);

		$eDeclaration = $this->createDeclaration();
		$eProof = $this->depositInvoice('Garage Martin', '4412', '2026-08-02', 1200.0, [200.0]);

		$this->assertTrue($this->reload($eProof)->acceptDelete(), 'contrôle du décor : le justificatif libre se supprime');

		$this->synchronize($eDeclaration, [$eProof['id']]);

		$this->assertTrue($this->reload($eProof)['declared'], 'la demande le cite');
		$this->assertFalse($this->reload($eProof)->acceptDelete(), 'cité par la demande, il ne se supprime pas');

		$eProofOther = $this->depositInvoice('Coopérative du Pré', 'F-2026-118', '2026-12-14', 600.0, [100.0]);
		$this->synchronize($eDeclaration, [$eProofOther['id']]);

		$this->assertTrue($this->reload($eProof)->acceptDelete(), 'retiré de la demande, il se supprime de nouveau');

	}

	/**
	 * La suppression a contrôlé le justificatif avant qu'une demande le cite : le Lib relit la citation sous verrou.
	 */
	public function testProofDeclaredAfterTheCheckIsNotDeleted(): void {

		$this->connectAs(\structure\Role::FULL);

		$eDeclaration = $this->createDeclaration();
		$eProof = $this->reload($this->depositInvoice('Garage Martin', '4412', '2026-08-02', 1200.0, [200.0]));

		$this->assertTrue($eProof->acceptDelete(), 'contrôle du décor : le justificatif libre se supprime');

		$this->synchronize($eDeclaration, [$eProof['id']]);

		$fw = new \FailWatch();
		\proof\ProofLib::delete($eProof);

		$this->assertTrue($fw->has('Proof::delete.declared'), 'cité entre le contrôle et la suppression, il est refusé');
		$this->assertEquals(\proof\Proof::ACTIVE, $this->reload($eProof)['status'], 'et reste à sa place');

	}

	/**
	 * Qui détache sans demander la disparition du document, comme le remplacement d'un procès-verbal
	 * d'affectation, laisse en place le justificatif qu'une demande cite, sans refus.
	 */
	public function testDeclaredProofIsKeptWithoutRefusal(): void {

		$this->connectAs(\structure\Role::FULL);

		$eDeclaration = $this->createDeclaration();
		$eProof = $this->depositInvoice('Garage Martin', '4412', '2026-08-02', 1200.0, [200.0]);
		$eProofFree = $this->depositInvoice('Coopérative du Pré', 'F-2026-118', '2026-12-14', 600.0, [100.0]);

		$this->synchronize($eDeclaration, [$eProof['id']]);

		$fw = new \FailWatch();
		\proof\ProofLib::deleteIfFree($eProof);
		\proof\ProofLib::deleteIfFree($eProofFree);

		$this->assertTrue($fw->ok(), 'aucun refus');
		$this->assertEquals(\proof\Proof::ACTIVE, $this->reload($eProof)['status'], 'le justificatif cité reste à sa place');
		$this->assertTrue($this->reload($eProofFree)->empty() or $this->reload($eProofFree)['status'] === \proof\Proof::DELETED, 'le justificatif libre est supprimé');

	}

	/**
	 * Le menu d'un justificatif donne la raison du refus de suppression : elle suit acceptDelete(), dans l'ordre où
	 * ProofLib::delete() refuse, et nomme la demande la plus récente qui le déclare.
	 */
	public function testDeleteRefusalFollowsAcceptDelete(): void {

		$this->connectAs(\structure\Role::FULL);

		$eProofFree = $this->reload($this->depositInvoice('Garage Martin', '4412', '2026-08-02', 1200.0, [200.0]));

		$this->assertTrue($eProofFree->acceptDelete(), 'contrôle du décor : le justificatif libre se supprime');
		$this->assertEquals(NULL, $eProofFree->getDeleteRefusal(), 'libre, il n\'a aucune raison de refus');
		$this->assertTrue($eProofFree['cDeclarationProof']->empty(), 'et aucune demande ne le déclare');

		$eDeclarationOld = $this->createDeclaration();
		$eProofDeclared = $this->depositInvoice('Coopérative du Pré', 'F-2026-118', '2026-12-14', 600.0, [100.0]);
		$this->synchronize($eDeclarationOld, [$eProofDeclared['id']]);

		$eDeclaration = $this->createDeclaration('2026-11-01', '2026-11-30');
		$this->synchronize($eDeclaration, [$eProofDeclared['id']]);

		$eProofDeclared = $this->reload($eProofDeclared);

		$this->assertFalse($eProofDeclared->acceptDelete(), 'déclaré, il ne se supprime pas');
		$this->assertEquals('declared', $eProofDeclared->getDeleteRefusal(), 'et le menu dit pourquoi');
		$this->assertEquals($eDeclaration['id'], $eProofDeclared['cDeclarationProof']->first()['declaration']['id'], 'en nommant la demande la plus récente');

		$eProofBoth = $this->depositInvoice('Garage Martin', '4413', '2026-08-03', 240.0, [40.0]);
		$this->synchronize($eDeclaration, [$eProofDeclared['id'], $eProofBoth['id']]);
		// À une opération bancaire et non à une écriture, qui recevrait le numéro en pièce : la pièce passe avant le
		// rattachement (`documented`), et le cas éprouve le rattachement contre la déclaration
		$this->assertTrue($this->attachCashflow($this->reload($eProofBoth), $this->createBankCashflow(\bank\Cashflow::DEBIT, -240.0, 'Garage Martin'))->ok(), 'contrôle du décor : le justificatif déclaré se rattache');

		$eProofBoth = $this->reload($eProofBoth);

		$this->assertFalse($eProofBoth->acceptDelete(), 'rattaché et déclaré, il ne se supprime pas');
		$this->assertEquals('attached', $eProofBoth->getDeleteRefusal(), 'le rattachement passe en premier, comme dans ProofLib::delete()');

		$eProofAttached = $this->reload($this->depositOk());
		$this->assertTrue($this->attachOperation($eProofAttached, $this->createOperationGroup(14.0, 'Écriture du justificatif rattaché'))->ok(), 'contrôle du décor : le justificatif se rattache');

		$eProofAttached = $this->reload($eProofAttached);

		$this->assertFalse($eProofAttached->acceptDelete(), 'rattaché, il ne se supprime pas');
		$this->assertEquals('attached', $eProofAttached->getDeleteRefusal(), 'et le menu dit pourquoi');

	}

	public function testDeletedDeclarationFreesTheProof(): void {

		$this->connectAs(\structure\Role::FULL);

		$eProof = $this->depositInvoice('Garage Martin', '4412', '2026-08-02', 1200.0, [200.0]);

		$eDeclaration = $this->createDeclaration();
		$this->synchronize($eDeclaration, [$eProof['id']]);

		DeclarationLib::delete($eDeclaration);

		$this->assertTrue(DeclarationProofLib::getByDeclaration($eDeclaration)->empty(), 'la demande supprimée ne laisse aucune facture');
		$this->assertTrue($this->reload($eProof)->acceptDelete(), 'et le justificatif se supprime de nouveau');

		$eDeclaration = $this->createDeclaration();
		$this->synchronize($eDeclaration, [$eProof['id']]);

		DeclarationProofLib::deleteByFinancialYear($this->getFinancialYear());

		$this->assertTrue(DeclarationProofLib::getByDeclaration($eDeclaration)->empty(), 'l\'exercice supprimé emporte les factures de ses demandes');

	}

	public function testPageResetsADraftAndFreesItsInvoice(): void {

		$this->connectAuthor();

		$eDeclaration = $this->createDeclaration();
		$eProof = $this->depositInvoice('Garage Martin', '4412', '2026-08-02', 1200.0, [200.0]);
		$this->synchronize($eDeclaration, [$eProof['id']]);

		$eDeclarationOther = $this->createDeclaration('2026-11-01', '2026-11-30');
		$eProofOther = $this->depositInvoice('Coopérative du Pré', 'F-2026-118', '2026-11-14', 600.0, [100.0]);
		$this->synchronize($eDeclarationOther, [$eProofOther['id']]);

		// Une déclaration ne se remet à zéro qu'une fois sa période finie
		$this->setClock('2027-01-10 10:00:00');

		$this->assertFalse($this->reload($eProof)->acceptDelete(), 'contrôle du décor : cité, le justificatif ne se supprime pas');

		$periods = $this->getPeriodsReset();
		$transactions = \ModuleModel::getTransactionStates();

		$action = $this->runPage('doReset', 'POST', ['id' => (string)$eDeclaration['id']], 'vat/declaration');

		$this->assertTrue($action instanceof \ReloadAction, 'la remise à zéro passe, pas '.get_class($action));
		$this->assertEquals($transactions, \ModuleModel::getTransactionStates(), 'sans transaction laissée ouverte');
		$this->assertFalse(Declaration::model()->whereId($eDeclaration['id'])->exists(), 'la déclaration et ses valeurs saisies sont effacées');
		$this->assertTrue(DeclarationProofLib::getByDeclaration($eDeclaration)->empty(), 'elle ne cite plus de facture');
		$this->assertTrue($this->reload($eProof)->acceptDelete(), 'le justificatif se supprime de nouveau');
		$this->assertEquals([...$periods, ['2026-12-01', '2026-12-31']], $this->getPeriodsReset(), 'le journal nomme la période remise à zéro');

		$eDeclarationOtherRead = Declaration::model()
			->select(['data'])
			->whereId($eDeclarationOther['id'])
			->get();

		$this->assertEquals(['0705' => 1000, '8002' => 1000], $eDeclarationOtherRead['data'], 'la déclaration de novembre garde ses valeurs');
		$this->assertFalse($this->reload($eProofOther)->acceptDelete(), 'et sa facture reste citée');

	}

	/**
	 * Une demande d'octobre 2026, lue sous l'exercice 2026 puis sous le suivant : assujettie au 01/07/2026, la structure
	 * n'était pas assujettie au premier jour de 2026 ; sortie de la TVA au 01/12/2026, elle ne l'est aucun jour de 2027.
	 * Au 20/12/2026, la page montre novembre à qui ne lui demande aucune période : octobre prouve qu'elle suit l'adresse.
	 */
	public function testEachRegimeTheProofLinksToADeclarationThatOpens(): void {

		$eProof = $this->depositDeclaredInvoice();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eProof): void {

			foreach(['2026', '2027'] as $year) {
				$this->applyRegime($this->financialYearByYear($year), $accountingMode, $hasVat);
			}

			\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', $hasVat === FALSE, '2024-01-01');
			\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', $hasVat, $hasVat ? '2026-07-01' : '2026-12-01');

			foreach([['2026', TRUE], ['2027', $hasVat]] as [$year, $isOpen]) {

				$label = $accountingMode.', '.($hasVat ? 'assujettie au 01/07/2026' : 'sortie de la TVA au 01/12/2026').', exercice '.$year;

				$this->viewFinancialYear($year);

				$this->assertEquals($isOpen ? $this->getDeclarationUrl() : NULL, $this->getDeclarationLink($eProof, $year, $accountingMode, $label), $label.' : le lien de la fiche');

				[$class, $path, $from] = $this->getDeclarationAnswer();

				$this->assertEquals($isOpen ? [\ViewAction::class, NULL] : [\NotExistsAction::class, NULL], [$class, $path], $label.' : la page de la déclaration');

				// Sous 2027, la page ne propose plus octobre, dont l'échéance tombe avant l'ouverture de l'exercice
				if($year === '2026') {
					$this->assertEquals('2026-10-01', $from, $label.' : la période que la page montre');
				}

			}

		});

	}

	/** Une structure qui n'a pas dit si elle est assujettie : la page s'ouvre sur la question, et la fiche y mène. */
	public function testWithoutAnAnswerTheProofLinksToTheQuestion(): void {

		$eProof = $this->depositDeclaredInvoice();

		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => NULL]);
		\structure\ConfigurationLib::forget($this->eStructure);

		// Le droit de répondre se lit sur la structure connectée, dont la sélection du décor ne charge pas cette colonne
		\structure\Structure::getConnected()['isLegal'] = $this->getStructureFull()['isLegal'];

		$this->viewFinancialYear('2026');

		$this->assertEquals($this->getDeclarationUrl(), $this->getDeclarationLink($eProof, '2026', \financialYear\FinancialYear::ACCOUNTING, 'sans réponse'), 'le lien de la fiche');
		$this->assertEquals([\ViewAction::class, ':hasVatGate', NULL], $this->getDeclarationAnswer(), 'la page de la déclaration pose la question');

	}

	/** Un justificatif cité par la demande d'octobre 2026, chaque exercice déclarant sa TVA au mois. */
	private function depositDeclaredInvoice(): \proof\Proof {

		$this->setClock('2026-12-20 10:00:00');
		$this->connectAuthor();

		foreach(\financialYear\FinancialYearLib::getAll() as $eFinancialYear) {
			// Sans le Lib : le régime de TVA se confirme à l'ouverture de l'exercice, dont ces cas ne jouent pas le formulaire
			\financialYear\FinancialYear::model()->update($eFinancialYear, ['vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]);
		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eProof = $this->depositInvoice('Garage Martin', '4412', '2026-10-02', 1200.0, [200.0]);

		$fw = $this->synchronize($this->createDeclaration('2026-10-01', '2026-10-31'), [$eProof['id']]);

		$this->assertTrue($fw->ok(), 'contrôle du décor : la demande cite le justificatif');

		return $eProof;

	}

	/**
	 * L'exercice que la personne a sélectionné, en mémoire seulement : l'adresse (`financialYear`) le garderait pour ce
	 * membre au-delà du test. `tearDown()` vide cette mémoire.
	 */
	private function viewFinancialYear(string $year): void {

		new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached')->setValue(NULL, [
			'structure-member-view-'.static::STRUCTURE.'-'.\user\ConnectionLib::getOnline()['id'] => ['viewAccountingYear' => $this->financialYearByYear($year)['id']],
		]);

	}

	private function getDeclarationUrl(): string {
		return '/declaration-de-tva?structure='.static::STRUCTURE.'&from=2026-10-01&tab=cerfa';
	}

	/**
	 * L'adresse que la fiche donne à la demande qui cite le justificatif, NULL quand elle n'en montre que le nom. La fiche se
	 * lit sous l'exercice et la tenue que le cas a posés.
	 */
	private function getDeclarationLink(\proof\Proof $eProof, string $year, string $accountingMode, string $label): ?string {

		$action = $this->runPage('index', 'GET', ['id' => (string)$eProof['id']], 'proof/proof');

		$this->assertTrue($action instanceof \ViewAction, $label.' : la fiche s\'ouvre, pas '.$action::class);

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$this->assertEquals(
			['startDate' => $year.'-01-01', 'accountingMode' => $accountingMode],
			$data->eStructure['eFinancialYear']->extracts(['startDate', 'accountingMode']),
			$label.' : contrôle du décor, l\'exercice sélectionné'
		);

		$presentation = new \proof\ProofUi()->getReadPresentation($data->e, $data->acceptRead);

		$this->assertTrue(str_contains($presentation, 'du 01/10/2026 au 31/10/2026'), $label.' : la fiche nomme la demande');

		return (preg_match('#<a href="(/declaration-de-tva[^"]*)"#', $presentation, $match) === 1) ? $match[1] : NULL;

	}

	/**
	 * Ce que répond l'adresse que donne la fiche : la classe de l'action, sa vue quand ce n'est pas celle de la page, et le
	 * premier jour de la période montrée. La page qui pose la question n'a pas encore choisi de période.
	 */
	private function getDeclarationAnswer(): array {

		parse_str(parse_url($this->getDeclarationUrl(), PHP_URL_QUERY), $input);

		$action = $this->runPage('/declaration-de-tva', 'GET', $input, 'vat/vat');

		if($action instanceof \ViewAction === FALSE) {
			return [$action::class, NULL, NULL];
		}

		return [
			$action::class,
			new \ReflectionProperty(\ViewAction::class, 'path')->getValue($action),
			new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->vatParameters['from'] ?? NULL,
		];

	}

	/** Les périodes des remises à zéro que porte le journal de la structure. */
	private function getPeriodsReset(): array {

		return \securing\Log::model()
			->select(['data'])
			->whereEvent(\securing\LogSetting::EVENT_VAT_CERFA_RESET)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\securing\Log $eLog) => [$eLog['data']['from'], $eLog['data']['to']]);

	}

	/**
	 * Un justificatif d'achat déposé, dont les valeurs sont posées sans `build()` : la lecture les pose de la même façon,
	 * et ce cas ne regarde que ce qu'une demande en retient.
	 *
	 * @param float[] $vats Une TVA par taux
	 */
	private function depositInvoice(string $thirdPartyName, string $number, string $date, float $amount, array $vats, string $direction = \proof\Proof::IN): \proof\Proof {

		$eProof = $this->depositOk();

		\proof\Proof::model()->update($eProof, [
			'direction' => $direction,
			'thirdPartyName' => $thirdPartyName,
			'number' => $number,
			'date' => $date,
			'amount' => $amount,
			'vatByRate' => array_map(fn(float $vat) => ['rate' => 20.0, 'base' => $vat * 5, 'amount' => $vat], $vats),
			'currency' => 'EUR',
		]);

		return \proof\Proof::model()
			->select(DeclarationProofLib::PROOF_PROPERTIES)
			->whereId($eProof['id'])
			->get();

	}

	/**
	 * Une 3519 de décembre au brouillon, posée sans `build()` : son panneau n'écrit que la demande, et ce cas ne regarde que
	 * les factures qu'elle cite.
	 */
	private function createDeclaration(string $from = '2026-12-01', string $to = '2026-12-31'): Declaration {

		$eDeclaration = new Declaration([
			'from' => $from,
			'to' => $to,
			'limit' => '2027-01-24',
			'status' => Declaration::DRAFT,
			'cerfa' => Declaration::CA3,
			'cerfaYear' => 2026,
			'financialYear' => $this->getFinancialYear(),
			'data' => ['0705' => 1000, '8002' => 1000],
			'refundFirst' => TRUE,
			'refundBankAccount' => new \bank\BankAccount(),
		]);

		DeclarationLib::create($eDeclaration);

		return $eDeclaration;

	}

	private function synchronize(Declaration $eDeclaration, array $proofIds): \FailWatch {

		$fw = new \FailWatch();

		DeclarationProofLib::synchronizeDeclaration($eDeclaration, $proofIds);

		return $fw;

	}

}
?>
