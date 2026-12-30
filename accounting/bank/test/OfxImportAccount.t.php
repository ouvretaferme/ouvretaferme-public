<?php
namespace bank;

/**
 * Un fichier OFX et le compte où il s'importe.
 *
 * Les mouvements des jours qu'une synchronisation Enable Banking a déjà couverts n'entrent pas d'office, pour ne
 * pas importer deux fois le même sous deux identifiants : écartés si le compte en porte l'opération, ils
 * attendent sinon qu'on les tranche (R-16d). Ces jours sont les jours synchronisés du compte
 * importé, et d'aucun autre, le premier compris. La boucle comparait un jour à la date et l'heure du
 * début de la synchronisation (`'2026-03-01' < '2026-03-01 00:00:00'` en chaînes), et lisait les
 * synchronisations de tous les comptes de la structure.
 *
 * Un fichier qui ne dit pas de quel compte il vient ne se perd pas : il s'importe dans le compte choisi
 * quand celui-ci ne porte pas d'identifiants OFX, et attend le choix du compte sinon.
 *
 * Lancement : dev/test package=bank file=OfxImportAccount
 */
class OfxImportAccountTest extends BankFixtureTest {

	public function testSynchronizedDaysOfTheAccountAreSkipped(): void {

		$this->cover($this->getBankAccount(), $this->getDay(-10), $this->getDay(-9));

		[$fw, $eImport] = $this->import($this->getOfx([
			$this->getDay(-10) => 'premier jour synchronisé',
			$this->getDay(-9) => 'dernier jour synchronisé',
			$this->getDay(-8) => 'jour libre',
		]), $this->getBankAccount());

		$this->assertTrue($fw->ok(), 'l\'import passe, lu : '.json_encode($fw->get()));
		$this->assertEquals(['jour libre'], $this->getNames($eImport), 'seul le jour que la synchronisation ne couvre pas entre, premier jour compris');

	}

	/**
	 * Le 21/12/2026, une structure a supprimé les opérations synchronisées d'un mois puis déposé l'OFX du même
	 * mois : ses mouvements étaient écartés sans un mot, et l'import se disait complet.
	 */
	public function testSynchronizedMovementWithoutOperationWaits(): void {

		$eBankAccount = $this->getBankAccount();
		$eImportSynchronization = $this->cover($eBankAccount, $this->getDay(-10), $this->getDay(-9));

		$this->insertSynchronized($eImportSynchronization, 'synchro-gardee', $this->getDay(-10));
		$this->insertSynchronized($eImportSynchronization, 'synchro-supprimee', $this->getDay(-9));
		$this->deleteCashflow('synchro-supprimee');

		$ofx = $this->getOfx([
			$this->getDay(-10) => 'encore présente',
			$this->getDay(-9) => 'supprimée',
			$this->getDay(-8) => 'jour libre',
		]);

		[$fw, $eImport] = $this->import($ofx, $eBankAccount);
		$eImport = ImportLib::getById($eImport['id']);

		$this->assertTrue($fw->ok(), 'l\'import passe, lu : '.json_encode($fw->get()));
		$this->assertEquals(['jour libre'], $this->getNames($eImport), 'seul le jour libre entre d\'office');
		$this->assertEquals(['supprimée'], array_values(array_column($eImport->getPending(), 'name')), 'le mouvement sans opération attend, celui qui en a une non');
		$this->assertEquals(1, count($eImport['result']['covered']), 'celui qui a son opération est compté');
		$this->assertEquals(Import::PARTIAL, $eImport['status'], 'l\'import n\'est pas dit complet');
		$this->assertTrue($eImport->acceptPending(), 'le panneau qui tranche s\'ouvre');
		$this->assertEquals(1, ImportLib::countPending($eBankAccount), 'la page des opérations le signale');
		$this->assertEquals([['import' => $eImportSynchronization['id'], 'count' => 1, 'from' => $this->getDay(-9), 'to' => $this->getDay(-9)]], $eImport->getPendingByImport(), 'avec l\'import qui couvre son jour');

		[, $eImportAgain] = $this->import($ofx, $eBankAccount);
		$this->assertEquals([], ImportLib::getById($eImportAgain['id'])->getPending(), 'le même fichier déposé deux fois ne le propose qu\'une fois');

		$this->assertEquals([], StatementReadLib::importPending($eImport, \structure\Structure::getConnected(), array_keys($eImport->getPending())), 'rien n\'est écarté au geste');

		$eImport = ImportLib::getById($eImport['id']);

		$this->assertEquals(['supprimée', 'jour libre'], $this->getNames($eImport), 'importé, il devient une opération');
		$this->assertEquals([], $eImport->getPending(), 'et n\'attend plus');

	}

	/**
	 * L'opération d'une autre ligne du fichier, déjà importée un jour libre, n'est pas l'équivalent d'un mouvement
	 * de même montant : à l'import comme au choix du compte, celui du jour synchronisé attend.
	 */
	public function testMovementOfTheSameFileIsNotAnEquivalent(): void {

		foreach(['import', 'choix du compte'] as $path) {

			$eBankAccount = self::createBankAccount();

			if($path === 'choix du compte') {
				$eBankAccount['bankId'] = '11111';
				$eBankAccount['accountId'] = '22222';
				// Sans build() : seuls comptent des identifiants qui ne sont pas ceux du fichier
				BankAccount::model()->select(['bankId', 'accountId'])->update($eBankAccount);
			}

			$ofx = $this->getOfx([$this->getDay(-9) => 'jour synchronisé', $this->getDay(-8) => 'jour libre']);
			$ofxFirst = preg_replace('/<STMTTRN>(?:(?!<\/STMTTRN>).)*jour synchronisé.*?<\/STMTTRN>/s', '', $ofx);

			$deposit = fn(string $content) => ($path === 'import') ? $this->import($content, $eBankAccount)[1] : $this->chooseAccount($content, $eBankAccount);

			$eImportFirst = $deposit($ofxFirst);
			$this->assertEquals(['jour libre'], $this->getNames($eImportFirst), $path.' : le premier fichier n\'a que le jour libre');

			$this->cover($eBankAccount, $this->getDay(-10), $this->getDay(-9));

			$eImport = ImportLib::getById($deposit($ofx)['id']);

			$this->assertEquals(['jour synchronisé'], array_values(array_column($eImport->getPending(), 'name')), $path.' : le mouvement du jour synchronisé attend');

		}

	}

	/**
	 * Une banque change ses identifiants d'un export à l'autre : le second fichier rend les mêmes opérations sous d'autres
	 * FITID. Elles n'entrent pas une seconde fois, et la seconde dépense du même jour et du même montant, absente du
	 * premier, entre. De même au choix du compte.
	 */
	public function testOperationsOfAnotherFileAreAlreadyImported(): void {

		foreach(['import', 'choix du compte'] as $path) {

			$eBankAccount = self::createBankAccount();

			if($path === 'choix du compte') {
				$eBankAccount['bankId'] = '11111';
				$eBankAccount['accountId'] = '22222';
				// Sans build() : seuls comptent des identifiants qui ne sont pas ceux du fichier
				BankAccount::model()->select(['bankId', 'accountId'])->update($eBankAccount);
			}

			$deposit = fn(string $content) => ImportLib::getById((($path === 'import') ? $this->import($content, $eBankAccount)[1] : $this->chooseAccount($content, $eBankAccount))['id']);

			$movements = [$this->getDay(-10) => 'premier', $this->getDay(-9) => 'deuxième', $this->getDay(-8) => 'troisième'];

			$this->assertEquals(['premier', 'deuxième', 'troisième'], $this->getNames($deposit($this->getOfx($movements))), $path.' : le premier fichier entre');

			$ofx = $this->getOfx($movements + [$this->getDay(-7) => 'quatrième']);
			preg_match('/<STMTTRN>(?:(?!<\/STMTTRN>).)*deuxième.*?<\/STMTTRN>/s', $ofx, $matches);
			$twin = preg_replace(['/<FITID>\S+/', '/deuxième/'], ['<FITID>jumelle-'.uniqid(), 'jumelle'], $matches[0]);

			$eImport = $deposit(str_replace($matches[0], $matches[0].$twin, $ofx));

			$this->assertEquals(['jumelle', 'quatrième'], $this->getNames($eImport), $path.' : seules entrent la jumelle et l\'opération du jour libre');
			$this->assertEquals(3, count($eImport['result']['alreadyImported']), $path.' : les trois autres sont comptées déjà importées');
			$this->assertEquals([], $eImport->getPending(), $path.' : rien n\'attend');
			$this->assertEquals(5, Cashflow::model()->whereAccount($eBankAccount)->count(), $path.' : le compte porte cinq opérations');

		}

	}

	/** Un fichier qui commence en cours de semaine ne rend pas la dépense de l'avant-veille : celle du même montant qu'il porte est neuve. */
	public function testOperationBeforeTheFileIsNotAnEquivalent(): void {

		$eBankAccount = self::createBankAccount();

		$this->import($this->getOfx([$this->getDay(-10) => 'avant-veille', $this->getDay(-3) => 'dernière']), $eBankAccount);
		[, $eImport] = $this->import($this->getOfx([$this->getDay(-8) => 'neuve', $this->getDay(-3) => 'dernière']), $eBankAccount);

		$this->assertEquals(['neuve'], $this->getNames($eImport), 'la dépense neuve entre, la dernière est déjà importée');

	}

	/** Une banque qui garde ses identifiants : l'opération reconnue par le sien n'est pas aussi l'équivalent de la jumelle, neuve dans le second fichier. */
	public function testTwinOfARecognizedOperationEnters(): void {

		$eBankAccount = self::createBankAccount();
		$ofx = $this->getOfx([$this->getDay(-10) => 'première']);

		$this->import($ofx, $eBankAccount);

		preg_match('/<STMTTRN>.*?<\/STMTTRN>/s', $ofx, $matches);
		$twin = preg_replace(['/<FITID>\S+/', '/première/'], ['<FITID>jumelle-'.uniqid(), 'jumelle'], $matches[0]);

		[, $eImport] = $this->import(str_replace($matches[0], $matches[0].$twin, $ofx), $eBankAccount);

		$this->assertEquals(['jumelle'], $this->getNames($eImport), 'la jumelle entre');
		$this->assertEquals(1, count($eImport['result']['alreadyImported']), 'la première est comptée déjà importée, une fois');

	}

	/** Un export de midi porte la première dépense ; le suivant rend la seconde, du même montant, avant elle. */
	public function testTwinListedFirstEnters(): void {

		$eBankAccount = self::createBankAccount();

		$this->import($this->getOfx([$this->getDay(-10) => 'boulangerie']), $eBankAccount);

		$ofx = str_replace(str_replace('-', '', $this->getDay(-9)), str_replace('-', '', $this->getDay(-10)), $this->getOfx([
			$this->getDay(-9) => 'essence',
			$this->getDay(-10) => 'boulangerie',
		]));

		[, $eImport] = $this->import($ofx, $eBankAccount);

		$this->assertEquals(['essence'], $this->getNames($eImport), 'le libellé départage deux dépenses du même jour');

	}

	/** Des opérations hors de la période déclarée par leur fichier, à l'un puis à l'autre des deux imports. */
	public function testOperationsOutOfTheDeclaredPeriodAreRecognized(): void {

		$movements = [$this->getDay(-10) => 'débord', $this->getDay(-5) => 'dans la période'];
		$narrow = fn(string $ofx) => str_replace('<DTSTART>'.str_replace('-', '', $this->getDay(-10)), '<DTSTART>'.str_replace('-', '', $this->getDay(-5)), $ofx);

		foreach(['premier fichier' => [$narrow, fn(string $ofx) => $ofx], 'second fichier' => [fn(string $ofx) => $ofx, $narrow]] as $label => [$first, $second]) {

			$eBankAccount = self::createBankAccount();

			$this->import($first($this->getOfx($movements)), $eBankAccount);
			$this->import($second($this->getOfx($movements)), $eBankAccount);

			$this->assertEquals(2, Cashflow::model()->whereAccount($eBankAccount)->count(), $label.' : le compte porte deux opérations');

		}

	}

	/**
	 * Un fichier d'avril porte une dépense de carte du mois d'avant, hors de la période qu'il déclare : elle ne dit rien
	 * du prélèvement du même montant deux jours plus tard, que porte le fichier de mars. Dans les deux ordres.
	 */
	public function testOperationOutOfTheDeclaredPeriodHidesNoNeighbour(): void {

		$recent = fn() => str_replace(
			'<DTSTART>'.str_replace('-', '', $this->getDay(-20)),
			'<DTSTART>'.str_replace('-', '', $this->getDay(-10)),
			$this->getOfx([$this->getDay(-20) => 'carte', $this->getDay(-5) => 'récente'])
		);
		$old = fn() => $this->getOfx([$this->getDay(-25) => 'ancienne', $this->getDay(-18) => 'prélèvement', $this->getDay(-11) => 'fin']);

		foreach(['le plus récent d\'abord' => [$recent, $old], 'le plus ancien d\'abord' => [$old, $recent]] as $label => [$first, $second]) {

			$eBankAccount = self::createBankAccount();

			$this->import($first(), $eBankAccount);
			$this->import($second(), $eBankAccount);

			$this->assertEquals(5, Cashflow::model()->whereAccount($eBankAccount)->count(), $label.' : les cinq opérations entrent');

		}

	}

	/** De même contre l'opération d'un relevé PDF, que la ligne du même jour prend avant celle du jour synchronisé. */
	public function testOperationOfAStatementGoesToTheMovementOfItsDay(): void {

		foreach(['import', 'choix du compte'] as $path) {

			$eBankAccount = self::createBankAccount();

			if($path === 'choix du compte') {
				$eBankAccount['bankId'] = '11111';
				$eBankAccount['accountId'] = '22222';
				// Sans build() : seuls comptent des identifiants qui ne sont pas ceux du fichier
				BankAccount::model()->select(['bankId', 'accountId'])->update($eBankAccount);
			}

			$this->cover($eBankAccount, $this->getDay(-10), $this->getDay(-9));
			$this->insertSynchronized($this->cover($eBankAccount, $this->getDay(-8), $this->getDay(-7), Import::PDF), 'releve-'.uniqid(), $this->getDay(-8));

			$ofx = $this->getOfx([$this->getDay(-9) => 'jour synchronisé', $this->getDay(-8) => 'jour du relevé']);
			$eImport = ImportLib::getById((($path === 'import') ? $this->import($ofx, $eBankAccount)[1] : $this->chooseAccount($ofx, $eBankAccount))['id']);

			$this->assertEquals(['jour synchronisé'], array_values(array_column($eImport->getPending(), 'name')), $path.' : le mouvement du jour synchronisé attend');
			$this->assertEquals(1, count($eImport['result']['covered']), $path.' : celui du relevé est compté');

		}

	}

	/** L'exercice clos entre l'import et le geste : l'opération supprimée ne revient pas, et le mouvement attend encore. */
	public function testPendingMovementOfClosedFinancialYearIsRefused(): void {

		$eBankAccount = $this->getBankAccount();
		$ofx = $this->getOfx([$this->getDay(-9) => 'exercice clos']);
		preg_match('/<FITID>(\S+)/', $ofx, $matches);

		$this->insertSynchronized($this->cover($eBankAccount, $this->getDay(-10), $this->getDay(-9)), $matches[1], $this->getDay(-9));
		$this->deleteCashflow($matches[1]);

		[, $eImport] = $this->import($ofx, $eBankAccount);
		$eImport = ImportLib::getById($eImport['id']);
		$this->assertEquals(1, count($eImport->getPending()), 'le mouvement attend');

		// Sans Lib : la clôture entière n'est pas ce que le test éprouve
		\financialYear\FinancialYear::model()
			->whereStartDate('<=', $this->getDay(-9))
			->whereEndDate('>=', $this->getDay(-9))
			->update(['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => \Clock::date()]);
		\financialYear\FinancialYearLib::deleteCache(\structure\Structure::getConnected());

		$fw = new \FailWatch();
		StatementReadLib::importPending($eImport, \structure\Structure::getConnected(), array_keys($eImport->getPending()));

		// Les cas suivants relisent l'exercice, que la fin du test rouvre
		\financialYear\FinancialYearLib::deleteCache(\structure\Structure::getConnected());

		$this->assertTrue($fw->has('Import::pendingClosed'), 'le geste est refusé, lu : '.json_encode($fw->get()));
		$this->assertEquals(Cashflow::DELETED, Cashflow::model()->whereAccount($eBankAccount)->whereFitid($matches[1])->getValue('status'), 'l\'opération reste supprimée');
		$this->assertEquals(1, count(ImportLib::getById($eImport['id'])->getPending()), 'et le mouvement attend encore');

	}

	/** La page des imports mène au panneau qui tranche, sans proposer de supprimer un OFX (R-22). */
	public function testPendingMovementsAreOfferedOnTheImportsPage(): void {

		$eBankAccount = $this->getBankAccount();
		$this->cover($eBankAccount, $this->getDay(-10), $this->getDay(-10));

		[, $eImport] = $this->import($this->getOfx([$this->getDay(-10) => 'à trancher']), $eBankAccount);

		$eStructure = \structure\Structure::getConnected();
		$eStructure['eFinancialYear'] = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

		$eBankAccount = BankAccountLib::getById($eBankAccount['id']);
		ImportLib::fillConnection($eBankAccount);

		$html = new ImportUi()->getHead($eStructure, $eBankAccount, ImportLib::getTimeline(ImportLib::getChronology($eBankAccount), \Clock::date()));

		$this->assertTrue(str_contains($html, '/bank/import:pending'), 'le lien vers les mouvements à trancher est là');
		$this->assertTrue(str_contains($html, 'id='.$eImport['id'].'"'), 'pour cet import');
		$this->assertFalse(str_contains($html, '/bank/import:doDelete'), 'aucun bouton ne propose de le supprimer');

	}

	/** Un fichier qui ne laisse que des mouvements à trancher n'est pas un import vide ; ignorés, ils sont comptés. */
	public function testOnlyPendingMovementsAreIgnored(): void {

		$eBankAccount = $this->getBankAccount();
		$this->cover($eBankAccount, $this->getDay(-10), $this->getDay(-10));

		[$fw, $eImport] = $this->import($this->getOfx([$this->getDay(-10) => 'à trancher']), $eBankAccount);

		$this->assertTrue($fw->ok(), 'aucun refus, lu : '.json_encode($fw->get()));
		$this->assertEquals(Import::PARTIAL, $eImport['status'], 'l\'import est partiel');

		$eImport = ImportLib::getById($eImport['id']);
		StatementReadLib::ignorePending($eImport, array_keys($eImport->getPending()));
		$eImport = ImportLib::getById($eImport['id']);

		$this->assertEquals([], $eImport->getPending(), 'plus rien n\'attend');
		$this->assertEquals(1, count($eImport['result']['covered']), 'le mouvement ignoré est compté');
		$this->assertEquals([], $this->getNames($eImport), 'sans devenir une opération');

	}

	/** L'opération supprimée porte l'identifiant même du fichier, unique dans le compte : elle revient au lieu d'être doublée. */
	public function testPendingMovementRestoresItsDeletedOperation(): void {

		$eBankAccount = $this->getBankAccount();
		$ofx = $this->getOfx([$this->getDay(-9) => 'même identifiant']);
		preg_match('/<FITID>(\S+)/', $ofx, $matches);

		$eImportSynchronization = $this->cover($eBankAccount, $this->getDay(-10), $this->getDay(-9));
		$this->insertSynchronized($eImportSynchronization, $matches[1], $this->getDay(-9));

		[, $eImport] = $this->import($ofx, $eBankAccount);
		$this->assertEquals([], ImportLib::getById($eImport['id'])->getPending(), 'présente, elle écarte le mouvement');

		$this->deleteCashflow($matches[1]);

		[, $eImport] = $this->import($ofx, $eBankAccount);
		$eImport = ImportLib::getById($eImport['id']);
		$this->assertEquals(1, count($eImport->getPending()), 'supprimée, elle le laisse attendre');

		StatementReadLib::importPending($eImport, \structure\Structure::getConnected(), array_keys($eImport->getPending()));

		$cCashflow = Cashflow::model()->select(['id', 'status', 'import'])->whereAccount($eBankAccount)->whereFitid($matches[1])->getCollection();

		$this->assertEquals(1, $cCashflow->count(), 'une seule opération porte l\'identifiant');
		$this->assertEquals(Cashflow::WAITING, $cCashflow->first()['status'], 'elle est rétablie');
		$this->assertEquals($eImportSynchronization['id'], $cCashflow->first()['import']['id'], 'sous l\'import qui l\'avait apportée');
		$this->assertEquals([], ImportLib::getById($eImport['id'])->getPending(), 'plus rien n\'attend');

	}

	public function testSynchronizedDaysOfAnotherAccountAreImported(): void {

		$this->cover(self::createBankAccount(), $this->getDay(-10), $this->getDay(-9));

		[$fw, $eImport] = $this->import($this->getOfx([
			$this->getDay(-9) => 'jour synchronisé ailleurs',
		]), $this->getBankAccount());

		$this->assertTrue($fw->ok(), 'l\'import passe, lu : '.json_encode($fw->get()));
		$this->assertEquals(['jour synchronisé ailleurs'], $this->getNames($eImport), 'la synchronisation d\'un autre compte ne retire rien');

	}

	/**
	 * Le relevé de la carte à débit différé, que porte le même fichier que celui du compte, entre pendant
	 * une période synchronisée : la synchronisation ne rapporte du compte que le prélèvement groupé des
	 * dépenses de la carte, jamais leur détail. Le même fichier déposé une seconde fois ne le verse pas
	 * deux fois.
	 */
	public function testCardDetailEntersDuringSynchronization(): void {

		$this->cover($this->getBankAccount(), $this->getDay(-10), $this->getDay(-5));

		$ofx = $this->getOfx([
			$this->getDay(-8) => 'prélèvement groupé de la carte',
		], card: [
			$this->getDay(-9) => 'dépense carte synchronisée',
			$this->getDay(-7) => 'autre dépense carte synchronisée',
		]);

		[$fw, $eImport] = $this->import($ofx, $this->getBankAccount());

		$this->assertTrue($fw->ok(), 'l\'import passe, lu : '.json_encode($fw->get()));
		$this->assertEquals(['dépense carte synchronisée', 'autre dépense carte synchronisée'], $this->getNames($eImport), 'les dépenses de la carte entrent, la ligne du compte reste écartée');

		[, $eImportAgain] = $this->import($ofx, $this->getBankAccount());

		$this->assertEquals([], $this->getNames($eImportAgain), 'le même fichier ne verse pas une seconde fois les dépenses de la carte');
		$this->assertEquals(2, count($eImportAgain['result']['alreadyImported']), 'elles sont comptées comme déjà importées');

	}

	/**
	 * Le RIB du fichier, banque, guichet et compte, donne son IBAN au compte qui n'en a pas : la clé RIB du décor
	 * vaut 15, l'IBAN se calcule dessus. Un compte qui a le sien le garde, un fichier qui attend son compte ne
	 * donne rien.
	 */
	public function testFileGivesItsIbanToTheAccount(): void {

		$getIban = fn(BankAccount $eBankAccount) => BankAccount::model()->whereId($eBankAccount)->getValue('iban');

		$eBankAccount = self::createBankAccount();

		$this->import($this->getOfx([$this->getDay(-10) => 'iban du fichier']), $eBankAccount);

		$this->assertEquals('FR7699999000010000000000115', $getIban($eBankAccount), 'le RIB du fichier donne son IBAN au compte');

		$eBankAccountKept = self::createBankAccount();
		$eBankAccountKept['iban'] = 'FR7630004000031234567890143';
		// Sans build() : l'IBAN du décor est valide, et la fiche qui le saisit n'est pas ce que le test éprouve
		BankAccountLib::update($eBankAccountKept, ['iban']);

		$this->import($this->getOfx([$this->getDay(-10) => 'iban gardé']), $eBankAccountKept);

		$this->assertEquals('FR7630004000031234567890143', $getIban($eBankAccountKept), 'un IBAN déjà posé ne se remplace pas');

		$eBankAccountOther = new BankAccount([
			'description' => 'Compte identifié du décor '.uniqid(),
			'accountNumber' => \account\AccountSetting::BANK_ACCOUNT_CLASS,
			'bankId' => '11111',
			'accountId' => '22222',
		]);

		BankAccountLib::create($eBankAccountOther);

		[, $eImport] = $this->import($this->getOfx([$this->getDay(-10) => 'iban d\'un autre compte']), $eBankAccountOther);

		$this->assertEquals(Import::FULL, ImportLib::getById($eImport['id'])['status'], 'le fichier d\'un autre compte s\'importe sans compte');
		$this->assertEquals(NULL, $getIban($eBankAccountOther), 'et ne donne pas son IBAN');

	}

	/**
	 * Une banque qui ne numérote pas ses opérations : la ligne entre une fois, même si le fichier est déposé deux
	 * fois ou si un autre le chevauche, et deux dépenses jumelles du même jour restent deux.
	 */
	public function testMovementWithoutFitidEntersOnce(): void {

		$eBankAccount = $this->getBankAccount();

		$getOfx = fn(array $names) => preg_replace('/\s*<FITID>[^\n]*/', '', str_replace('jumelle bis', 'jumelle', $this->getOfx($names)));
		// Les trois lignes portent le même jour dans le fichier : getOfx() en indexe une par jour
		$twins = str_replace(str_replace('-', '', $this->getDay(-9)), str_replace('-', '', $this->getDay(-10)), $getOfx([
			$this->getDay(-10) => 'jumelle',
			$this->getDay(-9) => 'jumelle bis',
		]));

		[$fw, $eImport] = $this->import($twins, $eBankAccount);

		$this->assertTrue($fw->ok(), 'l\'import passe, lu : '.json_encode($fw->get()));
		$this->assertEquals(['jumelle', 'jumelle'], $this->getNames($eImport), 'les deux dépenses jumelles entrent');

		[, $eImportAgain] = $this->import($twins, $eBankAccount);

		$this->assertEquals([], $this->getNames($eImportAgain), 'le même fichier déposé de nouveau n\'ajoute rien');
		$this->assertEquals(2, count($eImportAgain['result']['alreadyImported']), 'ses lignes sont comptées comme déjà importées');

		[, $eImportOverlapping] = $this->import($getOfx([
			$this->getDay(-10) => 'jumelle',
			$this->getDay(-8) => 'suivante',
		]), $eBankAccount);

		$this->assertEquals(['suivante'], $this->getNames($eImportOverlapping), 'un fichier qui chevauche n\'ajoute que sa ligne neuve');

	}

	/**
	 * La balise FITID présente et vide, sans fermeture : elle avalait les suivantes, et deux prélèvements du même nom à
	 * un mois d'écart prenaient le même identifiant, le second passant pour déjà importé.
	 */
	public function testEmptyFitidIsNotTheNameOfTheMovement(): void {

		$ofx = preg_replace('/<FITID>[^\n]*/', '<FITID>', str_replace('jumelle bis', 'jumelle', $this->getOfx([
			$this->getDay(-10) => 'jumelle',
			$this->getDay(-9) => 'jumelle bis',
		])));

		$this->assertEquals(2, substr_count($ofx, "<FITID>\n"), 'contrôle du décor : les deux balises sont vides');

		[, $eImport] = $this->import($ofx, $this->getBankAccount());

		$this->assertEquals(['jumelle', 'jumelle'], $this->getNames($eImport), 'les deux opérations entrent, avec leur nom');

		// Un montant vide suivi d'un identifiant en chiffres donnait cet identifiant pour montant
		$ofxUnpriced = preg_replace(['/<TRNAMT>[^\n]*/', '/<FITID>[^\n]*/'], ['<TRNAMT>', '<FITID>123456'], $this->getOfx([$this->getDay(-8) => 'sans montant']));

		[, $eImportUnpriced] = $this->import($ofxUnpriced, $this->getBankAccount());

		$this->assertEquals([[], ['123456']], [$this->getNames($eImportUnpriced), $eImportUnpriced['result']['unpriced']], 'l\'opération sans montant est écartée sous son identifiant');

	}

	/** Un seul identifiant fermé dans le fichier ne rend pas aux autres, laissés vides, le nom de leur opération. */
	public function testEmptyFitidAmongClosedOnes(): void {

		$ofx = preg_replace('/<FITID>[^\n]*/', '<FITID>', str_replace('jumelle bis', 'jumelle', $this->getOfx([
			$this->getDay(-10) => 'jumelle',
			$this->getDay(-9) => 'jumelle bis',
			$this->getDay(-8) => 'identifiée',
		])));
		$ofx = preg_replace('/<FITID>(?=\s*<NAME>identifiée)/', '<FITID>decor-ferme-'.uniqid().'</FITID>', $ofx);

		$this->assertEquals([2, 1], [substr_count($ofx, "<FITID>\n"), substr_count($ofx, '</FITID>')], 'contrôle du décor : deux balises vides, une fermée');

		[, $eImport] = $this->import($ofx, $this->getBankAccount());

		$this->assertEquals(['jumelle', 'jumelle', 'identifiée'], $this->getNames($eImport), 'les trois opérations entrent');

	}

	/** Une opération dont la balise est mal fermée garde sa date, son montant et son nom. */
	public function testMovementBadlyClosedIsRead(): void {

		foreach(['jamais fermée' => '', 'fermée en minuscules' => '</stmttrn>', 'fermée avec un espace' => '</STMTTRN >'] as $label => $closing) {

			$ofx = str_replace('</STMTTRN>', $closing, $this->getOfx([
				$this->getDay(-10) => 'première '.$label,
				$this->getDay(-9) => 'seconde '.$label,
			]));

			$this->assertEquals([2, 0], [substr_count($ofx, '<STMTTRN>'), substr_count($ofx, '</STMTTRN>')], 'contrôle du décor : aucune opération n\'est bien fermée');

			[, $eImport] = $this->import($ofx, self::createBankAccount());

			$this->assertEquals(['première '.$label, 'seconde '.$label], $this->getNames($eImport), $label.' : les deux opérations entrent');
			$this->assertEquals([[], []], [$eImport['result']['undated'], $eImport['result']['unpriced']], $label.' : aucune n\'est écartée');

		}

	}

	/** Une ligne sans montant lisible entrerait pour 0,00 € : elle s'écarte, et l'import le dit. */
	public function testMovementWithoutAmountIsCounted(): void {

		foreach(['absent' => '', 'vide' => '<TRNAMT>', 'illisible' => '<TRNAMT>SOLDE'] as $label => $amount) {

			$ofx = $this->getOfx([
				$this->getDay(-10) => 'montant '.$label,
				$this->getDay(-9) => 'montant lu',
			]);

			[$fw, $eImport] = $this->import(preg_replace('/<TRNAMT>-12\.50/', $amount, $ofx, 1), self::createBankAccount());

			$this->assertTrue($fw->ok(), $label.' : l\'import passe, lu : '.json_encode($fw->get()));
			$this->assertEquals(['montant lu'], $this->getNames($eImport), $label.' : seule la ligne au montant lisible entre');
			$this->assertEquals([1, Import::PARTIAL], [count($eImport['result']['unpriced']), $eImport['status']], $label.' : l\'autre est comptée, l\'import n\'est pas complet');

		}

	}

	/** Une banque se déclare ISO-8859-1 et écrit en Windows-1252 : l'euro, l'apostrophe et l'accent se lisent. */
	public function testWindowsCharactersAreRead(): void {

		foreach(['8859-1', '1252'] as $charset) {

			$name = 'L’épicerie 12 € '.$charset;
			$ofx = str_replace('CHARSET:1252', 'CHARSET:'.$charset, $this->getOfx([$this->getDay(-10) => $name]));

			[, $eImport] = $this->import(mb_convert_encoding($ofx, 'Windows-1252', 'UTF-8'), self::createBankAccount());

			$this->assertEquals([$name], $this->getNames($eImport), 'le libellé déclaré '.$charset.' garde ses caractères');
			$this->assertTrue(str_contains(ImportLib::getById($eImport['id'])['ofx'] ?? $eImport['ofx'], $name), 'le fichier gardé aussi');

		}

	}

	/** Un fichier refusé avant toute écriture laisse à l'appelant la transaction qu'il a ouverte. */
	public function testRefusedFileKeepsTheTransactionOfItsCaller(): void {

		$noDate = preg_replace('/<(DTSTART|DTEND|DTPOSTED)>[^\n]*/', '', $this->getOfx([$this->getDay(-10) => 'sans date']));

		foreach(['Import::ofxFormat' => 'pas un relevé', 'Import::ofxDate' => $noDate] as $refusal => $content) {

			Cashflow::model()->beginTransaction();

			$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, 10.0, 'Écrit par l\'appelant '.$refusal);

			[$fw] = $this->import($content, $this->getBankAccount());

			$this->assertTrue($fw->has($refusal), 'le fichier est refusé, lu : '.json_encode($fw->get()));
			$this->assertTrue(Cashflow::model()->inCallerTransaction(), $refusal.' : la transaction de l\'appelant tient');
			$this->assertTrue(Cashflow::model()->whereId($eCashflow)->exists(), $refusal.' : son écriture aussi');

			Cashflow::model()->commit();

		}

	}

	/** L'IBAN que porte un fichier : écrit tel quel dans ACCTID, ou calculé sur le RIB, que ACCTKEY confirme. */
	public function testIbanOfTheFile(): void {

		$getIban = function(array $tags): ?string {

			$account = '';

			foreach($tags as $tag => $value) {
				$account .= '<'.$tag.'>'.$value.'</'.$tag.'>';
			}

			$ofx = new \DOMDocument();
			$ofx->loadHTML('<main><bankacctfrom>'.$account.'</bankacctfrom></main>', LIBXML_HTML_NOIMPLIED | LIBXML_NOERROR);

			return OfxParserLib::extractIban($ofx);

		};

		$this->assertEquals('FR7630006000011234567890189', $getIban(['bankid' => '30006', 'branchid' => '00001', 'acctid' => '12345678901']), 'le RIB donne l\'IBAN, clé RIB 89');
		$this->assertEquals('FR7630006000011234567890189', $getIban(['bankid' => '30006', 'branchid' => '00001', 'acctid' => '12345678901', 'acctkey' => '89']), 'la clé du fichier le confirme');
		$this->assertEquals(NULL, $getIban(['bankid' => '30006', 'branchid' => '00001', 'acctid' => '12345678901', 'acctkey' => '88']), 'une clé qui ne tombe pas juste ne donne rien');
		$this->assertEquals('FR9630004008230001234567A40', $getIban(['bankid' => '30004', 'branchid' => '00823', 'acctid' => '0001234567A']), 'une lettre du compte vaut un chiffre dans la clé RIB, A comme J');
		$this->assertEquals('FR7630006000011234567890189', $getIban(['acctid' => '30006 00001 12345678901 89']), 'le RIB entier dans ACCTID donne l\'IBAN');
		$this->assertEquals(NULL, $getIban(['acctid' => '30006 00001 12345678901 88']), 'sa clé doit tomber juste');
		$this->assertEquals('FR7630006000011234567890189', $getIban(['acctid' => 'FR76 3000 6000 0112 3456 7890 189']), 'un IBAN écrit dans ACCTID se lit tel quel');
		$this->assertEquals(NULL, $getIban(['bankid' => '30006', 'acctid' => '12345678901']), 'sans guichet, pas de RIB');
		$this->assertEquals(NULL, $getIban(['bankid' => 'CMCIFR2A', 'acctid' => '12345']), 'un fichier d\'une autre forme ne donne rien');

	}

	public function testFileWithoutAccountIsImported(): void {

		[$fw, $eImport] = $this->import($this->getOfx([
			$this->getDay(-10) => 'sans compte',
		], withAccount: FALSE), $this->getBankAccount());

		$this->assertTrue($fw->ok(), 'aucun refus, lu : '.json_encode($fw->get()));
		$this->assertTrue($eImport->notEmpty(), 'l\'import existe');
		$this->assertEquals(['sans compte'], $this->getNames($eImport), 'et porte son mouvement');

	}

	/**
	 * Un fichier d'un autre compte, ou qui ne dit pas le sien face à un compte qui en porte, s'importe sans
	 * compte et mène au choix du compte. Le 02/08/2026, 21 opérations d'une structure sont restées sans compte,
	 * derrière le bandeau « Un import bancaire n'a pas pu être finalisé » : l'import passait « complet »,
	 * rattaché à aucun compte, et l'écran du choix ne s'ouvrait pas à l'import.
	 */
	public function testFileOfAnotherAccountAwaitsItsAccount(): void {

		$eBankAccount = new BankAccount([
			'description' => 'Compte identifié du décor '.uniqid(),
			'accountNumber' => \account\AccountSetting::BANK_ACCOUNT_CLASS,
			'bankId' => '11111',
			'accountId' => '22222',
		]);

		BankAccountLib::create($eBankAccount);

		foreach(['un autre compte' => TRUE, 'aucun compte' => FALSE] as $case => $withAccount) {

			[$fw, $eImport] = $this->import($this->getOfx([
				$this->getDay(-10) => $case,
			], withAccount: $withAccount), $eBankAccount);

			$this->assertTrue($fw->ok(), $case.' : aucun refus, lu : '.json_encode($fw->get()));
			$this->assertTrue($eImport['account']->empty(), $case.' : l\'import rendu n\'a pas de compte, la page ouvre le choix');
			$this->assertTrue(ImportLib::getById($eImport['id'])->acceptUpdateAccount(), $case.' : le choix du compte est offert');
			$this->assertEquals([$case], $this->getNames($eImport), $case.' : le mouvement attend avec l\'import');

		}

	}

	/**
	 * Choisir le compte revient à importer dans ce compte : les jours qu'il a synchronisés s'écartent, ceux
	 * d'un relevé s'écartent en se comptant (R-16c), et ce qu'il porte déjà ne s'y verse pas une seconde
	 * fois. Le compte et le FITID étant uniques ensemble, le même fichier déposé deux fois levait au second
	 * choix.
	 */
	public function testAccountChosenAppliesTheImportRules(): void {

		$eBankAccount = new BankAccount([
			'description' => 'Compte identifié du décor '.uniqid(),
			'accountNumber' => \account\AccountSetting::BANK_ACCOUNT_CLASS,
			'bankId' => '11111',
			'accountId' => '22222',
		]);

		BankAccountLib::create($eBankAccount);

		$this->cover($eBankAccount, $this->getDay(-10), $this->getDay(-10));
		$this->cover($eBankAccount, $this->getDay(-9), $this->getDay(-9), Import::PDF);

		$ofx = $this->getOfx([
			$this->getDay(-10) => 'jour synchronisé',
			$this->getDay(-9) => 'jour d\'un relevé',
			$this->getDay(-8) => 'jour libre',
		]);

		$eImport = $this->chooseAccount($ofx, $eBankAccount);

		$this->assertEquals(['jour libre'], $this->getNames($eImport), 'seul le jour que le compte ne couvre pas reste');
		$this->assertEquals(1, count($eImport['result']['covered']), 'le jour du relevé est compté');
		$this->assertEquals(['jour synchronisé'], array_values(array_column($eImport->getPending(), 'name')), 'le mouvement du jour synchronisé, sans opération, attend');
		$this->assertEquals(1, count($eImport['result']['imported']), 'un seul mouvement importé');
		$this->assertEquals(Import::PARTIAL, $eImport['status'], 'l\'import est partiel');

		try {
			ImportLib::update(new Import(['id' => $eImport['id'], 'account' => $eBankAccount]), ['account']);
			$this->assertTrue(FALSE, 'un second envoi du choix est refusé');
		} catch(\NotExpectedAction) {
			$this->assertTrue(TRUE, 'un second envoi du choix est refusé');
		}

		$eImport = $this->chooseAccount($ofx, $eBankAccount);

		$this->assertEquals([], $this->getNames($eImport), 'le même fichier ne verse rien une seconde fois');
		$this->assertEquals(1, count($eImport['result']['alreadyImported']), 'le mouvement déjà présent est compté');
		$this->assertEquals(Import::NONE, $eImport['status'], 'l\'import n\'a rien importé');
		$this->assertEquals(1, Cashflow::model()->whereAccount($eBankAccount)->whereName('jour libre')->count(), 'le mouvement n\'est qu\'une fois dans le compte');

	}

	/** Un import en erreur ou qui n'a rien importé n'a aucun mouvement à verser : son compte ne se choisit pas. */
	public function testAccountChosenOnlyForImportedMovements(): void {

		foreach([Import::FULL => TRUE, Import::PARTIAL => TRUE, Import::NONE => FALSE, Import::ERROR => FALSE] as $status => $accepted) {
			$this->assertEquals($accepted, new Import(['account' => new BankAccount(), 'status' => $status])->acceptUpdateAccount(), $status);
		}

	}

	/** Le fichier s'importe sans compte, puis le compte se choisit comme dans l'écran du choix. */
	private function chooseAccount(string $ofx, BankAccount $eBankAccount): Import {

		[$fw, $eImport] = $this->import($ofx, $eBankAccount);

		$this->assertTrue($fw->ok() and $eImport['account']->empty(), 'l\'import attend son compte, lu : '.json_encode($fw->get()));

		$eImportChosen = ImportLib::getById($eImport['id']);
		$eImportChosen->build(['account'], ['account' => $eBankAccount['id']]);

		ImportLib::update($eImportChosen, ['account']);

		return ImportLib::getById($eImport['id']);

	}

	/** Une période couverte telle qu'`EnableBankingLib` ou la lecture d'un relevé la posent : du premier jour à 0 h au dernier à 23 h 59. */
	private function cover(BankAccount $eBankAccount, string $from, string $to, string $source = Import::ENABLE_BANKING): Import {

		$eImport = new Import([
			'filename' => 'synchronisation-du-decor',
			'account' => $eBankAccount,
			'source' => $source,
			'startDate' => $from.' 00:00:00',
			'endDate' => $to.' 23:59:59',
			'processedAt' => \Clock::datetime(),
			'status' => Import::FULL,
			'result' => [],
		]);

		ImportLib::create($eImport);

		return $eImport;

	}

	/** Une opération synchronisée du montant que portent les mouvements du décor. */
	private function insertSynchronized(Import $eImport, string $fitid, string $day): void {

		CashflowLib::insertMultiple(new \Collection([new Cashflow([
			'date' => $day,
			'bookingDate' => $day,
			'type' => Cashflow::DEBIT,
			'amount' => -12.5,
			'name' => 'synchronisée',
			'memo' => 'synchronisée',
			'fitid' => $fitid,
			'account' => $eImport['account'],
			'import' => $eImport,
			'apiOrder' => 0,
		])]));

	}

	private function deleteCashflow(string $fitid): void {
		CashflowLib::deleteCasfhlow(Cashflow::model()->select(Cashflow::getSelection())->whereAccount($this->getBankAccount())->whereFitid($fitid)->get());
	}

	private function import(string $ofx, BankAccount $eBankAccount): array {

		$filepath = tempnam(sys_get_temp_dir(), 'ofx');
		file_put_contents($filepath, $ofx);

		$fw = new \FailWatch();

		$eImport = ImportLib::importFile(\structure\Structure::getConnected(), $eBankAccount, $filepath, 'decor-compte.ofx');

		unlink($filepath);

		return [$fw, $eImport];

	}

	private function getNames(Import $eImport): array {

		return Cashflow::model()
			->select('name')
			->whereImport($eImport)
			->sort('date')
			->getColumn('name');

	}

	private function getDay(int $days): string {

		return date('Y-m-d', strtotime(\Clock::date().' '.$days.' days'));

	}

	/**
	 * @param array<string, string> $movements libellé par jour, sur le relevé du compte
	 * @param array<string, string> $card libellé par jour, sur le relevé d'une carte à débit différé, dont les FITID restent les mêmes d'un appel à l'autre
	 */
	private function getOfx(array $movements, bool $withAccount = TRUE, array $card = []): string {

		$transactions = '';

		foreach($movements as $day => $name) {
			$transactions .= '
				<STMTTRN>
					<TRNTYPE>DEBIT
					<DTPOSTED>'.str_replace('-', '', $day).'
					<TRNAMT>-12.50
					<FITID>decor-compte-'.uniqid().'
					<NAME>'.$name.'
				</STMTTRN>';
		}

		$account = $withAccount ? '
			<BANKACCTFROM>
				<BANKID>99999
				<BRANCHID>00001
				<ACCTID>00000000001
				<ACCTTYPE>CHECKING
			</BANKACCTFROM>' : '';

		return 'OFXHEADER:100
DATA:OFXSGML
VERSION:102
SECURITY:NONE
ENCODING:USASCII
CHARSET:1252
COMPRESSION:NONE
OLDFILEUID:NONE
NEWFILEUID:NONE

<OFX>
<BANKMSGSRSV1>
	<STMTTRNRS>
		<STMTRS>
			<CURDEF>EUR'.$account.'
			<BANKTRANLIST>
				<DTSTART>'.str_replace('-', '', array_key_first($movements)).'000000
				<DTEND>'.str_replace('-', '', array_key_last($movements)).'000000'.$transactions.'
			</BANKTRANLIST>
		</STMTRS>
	</STMTTRNRS>
</BANKMSGSRSV1>'.$this->getCardOfx($card).'
</OFX>';

	}

	private function getCardOfx(array $movements): string {

		if($movements === []) {
			return '';
		}

		$transactions = '';

		foreach($movements as $day => $name) {
			$transactions .= '
				<STMTTRN>
					<TRNTYPE>DEBIT
					<DTPOSTED>'.str_replace('-', '', $day).'
					<TRNAMT>-4.20
					<FITID>decor-carte-'.$day.'
					<NAME>'.$name.'
				</STMTTRN>';
		}

		return '
<CREDITCARDMSGSRSV1>
	<CCSTMTTRNRS>
		<CCSTMTRS>
			<CURDEF>EUR
			<CCACCTFROM>
				<ACCTID>4970000000000001
			</CCACCTFROM>
			<BANKTRANLIST>
				<DTSTART>'.str_replace('-', '', array_key_first($movements)).'000000
				<DTEND>'.str_replace('-', '', array_key_last($movements)).'000000'.$transactions.'
			</BANKTRANLIST>
		</CCSTMTRS>
	</CCSTMTTRNRS>
</CREDITCARDMSGSRSV1>';

	}

}
?>
