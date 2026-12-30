<?php
namespace account;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Le plan comptable au téléphone : chaque compte y garde son numéro, son journal, sa TVA et ses gestes. Il ne montre que
 * les opérations de l'exercice dont l'onglet est ouvert, avec celles de l'autre exercice dès 576 px, et l'interrupteur que
 * d'un compte qu'on peut éteindre ou rallumer. Une classe dit sous son nom ce que ses colonnes disent au bureau.
 *
 * La page est jouée puis sa vue rendue. Un cas ne lit que ce que l'écran montre (`PhoneFixture`), et le bureau garde ses
 * colonnes. Le rendu, l'appui long et le retrait des sous-comptes se jugent dans Chrome.
 *
 * Lancement : dev/test package=account file=PhoneAccountList
 */
class PhoneAccountListTest extends AccountingTest {

	use \structure\PageReplayFixture;
	use \main\PhoneFixture;

	private const string CLASS_CUSTOM = '707991';

	/** Un compte à trois chiffres du décor, présent au plan de chaque exercice. */
	private const string CLASS_SHIPPED = '606';

	private const string CLASS_TITLE = '70';

	public function testARowReadsLikeAnAccount(): void {

		$eAccount = $this->createAccount();

		$this->assertEquals([self::CLASS_CUSTOM, 'Ventes de test', 'Ventes', 'TVA 44571', '20 %', 'ActivéDésactivé'], $this->getLine('2026', $eAccount), 'son numéro, son nom, son journal, sa TVA et son interrupteur');

	}

	public function testEachAccountKeepsItsNumberAndItsGestures(): void {

		$this->createAccount();

		$cAccount = Account::model()
			->select(['id', 'class'])
			->whereFinancialYear($this->financialYearByYear('2026'))
			->getCollection();

		$expected = $cAccount->makeArray(function($eAccount, &$key) {
			$key = $eAccount['id'];
			return [(string)$eAccount['class'], (string)$eAccount['id'], (string)$eAccount['id']];
		});

		$found = [];

		foreach($this->getPhoneDocument($this->renderList('2026'))->querySelectorAll('#account-list > tbody > tr') as $row) {

			$link = $row->querySelector('a[href*="/account/:update"]');
			parse_str(parse_url($link?->getAttribute('href') ?? '', PHP_URL_QUERY) ?? '', $query);

			$found[(int)substr($row->id, strlen('account-'))] = [
				$this->getPhoneText($link),
				$query['id'] ?? '',
				$row->querySelector('[name="batch[]"]')?->getAttribute('value') ?? '',
			];

		}

		ksort($expected);
		ksort($found);

		$this->assertTrue(count($expected) > 100, 'contrôle du décor : le plan entier, '.count($expected).' comptes');
		$this->assertEquals($expected, $found, 'chaque compte a son numéro, qui ouvre sa modification, et sa case');

	}

	/** Une classe sans produit, tiers ni opération n'a que son numéro et son nom, et son compte de TVA dessous quand elle en a un. */
	public function testAClassKeepsItsVatAccountUnderItsName(): void {

		$cAccount = Account::model()
			->select(['id', 'class', 'vatClass'])
			->whereFinancialYear($this->financialYearByYear('2026'))
			->where(new \Sql('LENGTH(class) = 2'))
			->getCollection();

		$html = $this->renderList('2026');
		$phone = $this->getPhoneDocument($html);
		$desktop = $this->getDesktopDocument($html);
		$count = 0;

		foreach($cAccount as $eAccount) {

			$row = $this->getRow($phone, $eAccount);
			$expected = [];

			if($eAccount['vatClass'] !== NULL) {
				$expected[] = $eAccount['vatClass'];
				$count++;
			}

			$this->assertEquals(2, count($this->getValues($row)), 'classe '.$eAccount['class'].' : son numéro et son nom');
			$this->assertEquals($expected, array_map(fn(\Dom\Element $jump) => $jump->getAttribute('data-account'), iterator_to_array($row->querySelectorAll('.util-list-subject [data-account]'))), 'classe '.$eAccount['class'].' : son compte de TVA');
			$this->assertEquals($eAccount['vatClass'] !== NULL, str_ends_with($this->getValues($row)[1], 'TVA '.$eAccount['vatClass']), 'classe '.$eAccount['class'].' : la TVA se nomme');
			$this->assertEquals(count($expected), $this->getRow($desktop, $eAccount)->querySelectorAll('[data-account]')->length, 'classe '.$eAccount['class'].' : une seule fois au bureau');

		}

		$this->assertTrue($count > 0 and $count < $cAccount->count(), 'contrôle du décor : '.$count.' classe avec un compte de TVA sur '.$cAccount->count());

	}

	/** Ce que les colonnes d'une classe disent au bureau s'écrit sous son nom au téléphone, et chaque nombre garde son lien. */
	public function testAClassSaysUnderItsNameWhatItsColumnsSay(): void {

		$eAccount = $this->getShipped('2026', self::CLASS_TITLE);
		$eThirdParty = $this->createThirdParty();

		// Sans build() : l'écran ne donne pas de tiers à une classe, un état que porte le plan livré
		Account::model()->update($eAccount, ['thirdParty' => $eThirdParty]);

		$this->createProduct(self::CLASS_TITLE, self::CLASS_TITLE);
		$this->createProduct(NULL, self::CLASS_TITLE);
		$this->createOperations('2026', 1, self::CLASS_TITLE);
		$this->createOperations('2027', 3, self::CLASS_TITLE);

		$html = $this->renderList('2026');
		$details = 'Tiers de test · TVA 44571 · Produits pour particuliers 2 · Produits pour professionnels 1 · 1 opération';

		$links = [
			'/thirdParty/:view' => 1,
			'privateAccountNumber='.self::CLASS_TITLE => 1,
			'proAccountNumber='.self::CLASS_TITLE => 1,
		];

		foreach([
			'sous 576 px' => [$this->getPhoneDocument($html), $details, [1 => '2026']],
			'de 576 à 767 px' => [$this->getWidePhoneDocument($html), $details.' · 3 opérations en 2027', [1 => '2026', 3 => '2027']],
		] as $name => [$document, $expected, $years]) {

			$row = $this->getRow($document, $eAccount);

			$this->assertEquals([self::CLASS_TITLE, 'Ventes'.$expected], $this->getValues($row), $name.' : le numéro, le nom et tout ce que disent les colonnes');
			$this->assertEquals($expected, $this->normalize($this->getPhoneText($row->querySelector('.util-annotation'))), $name.' : dans une annotation, jamais au corps du titre');
			$this->assertEquals(array_map(fn(string $year) => $this->getJournalUrl($year, self::CLASS_TITLE), $years), $this->getLinks($row, '/livre-journal'), $name.' : chaque nombre ouvre le journal de son exercice');
			$this->assertEquals($links, array_combine(array_keys($links), array_map(fn(string $path) => $row->querySelectorAll('a[href*="'.$path.'"]')->length, array_keys($links))), $name.' : le tiers et les produits s\'ouvrent');

		}

	}

	/** Une classe dont seul l'autre exercice a des opérations n'ouvre pas une ligne vide sous 576 px. */
	public function testAClassWithoutOperationsInTheOpenTabStaysOnOneLine(): void {

		$eAccount = $this->getShipped('2026', '60');

		$this->createOperations('2027', 2, '60');

		$html = $this->renderList('2026');

		$this->assertEquals(0, $this->getRow($this->getPhoneDocument($html), $eAccount)->querySelectorAll('.util-annotation')->length, 'sous 576 px : rien');
		$this->assertEquals('2 opérations en 2027', $this->normalize($this->getPhoneText($this->getRow($this->getWidePhoneDocument($html), $eAccount)->querySelector('.util-annotation'))), 'dès 576 px : l\'autre exercice, sans point devant');

	}

	/** Au bureau, les valeurs d'une classe restent dans leurs colonnes, et aucune ne prend le corps du titre. */
	public function testAClassKeepsItsColumnsAtTheDesktop(): void {

		$eAccount = $this->getShipped('2026', self::CLASS_TITLE);

		// Sans build() : l'écran ne donne pas de tiers à une classe, un état que porte le plan livré
		Account::model()->update($eAccount, ['thirdParty' => $this->createThirdParty()]);

		$this->createProduct(self::CLASS_TITLE, self::CLASS_TITLE);
		$this->createOperations('2026', 1, self::CLASS_TITLE);
		$this->createOperations('2027', 3, self::CLASS_TITLE);

		$row = $this->getRow($this->getDesktopDocument($this->renderList('2026')), $eAccount);

		$this->assertEquals([self::CLASS_TITLE, 'Ventes'], array_slice(array_map(fn(\Dom\Element $cell) => $this->normalize($this->getPhoneText($cell)), iterator_to_array($row->querySelectorAll('td'))), 1, 2), 'son nom seul dans la colonne du libellé');
		$this->assertEquals(['Tiers de test', '44571', '', '3', '1', '1', '1'], array_map(fn(\Dom\Element $cell) => $this->normalize($this->getPhoneText($cell)), iterator_to_array($row->querySelectorAll('td.font-xs'))), 'le tiers, la TVA, les opérations et les produits, au corps de leur colonne');

	}

	/** Un compte masqué se lit barré et gris, au téléphone comme au bureau. Un compte désactivé est estompé, sans être barré. */
	public function testAMaskedAccountIsStruck(): void {

		$eAccount = $this->createAccount();
		$classes = ['tr-muted', 'tr-struck', 'tr-disabled'];

		foreach([
			'ordinaire' => [[], []],
			'masqué' => [['visible' => FALSE], ['tr-muted', 'tr-struck']],
			'masqué et désactivé' => [['status' => Account::INACTIVE], ['tr-muted', 'tr-struck', 'tr-disabled']],
			'désactivé' => [['visible' => TRUE], ['tr-disabled']],
		] as $name => [$update, $expected]) {

			// Sans build() : l'écran n'offre pas de masquer un compte
			if($update !== []) {
				Account::model()->update($eAccount, $update);
			}

			$html = $this->renderList('2026');

			foreach(['au téléphone' => $this->getPhoneDocument($html), 'au bureau' => $this->getDesktopDocument($html)] as $width => $document) {

				$row = $this->getRow($document, $eAccount);

				$this->assertEquals($expected, array_values(array_filter($classes, fn(string $class) => $row->classList->contains($class))), 'compte '.$name.', '.$width);

			}

		}

	}

	/** Le journal se change sur place, et un compte qui n'en a pas garde son « + ». Un compte masqué n'a ni l'un ni l'autre. */
	public function testTheJournalChangesInPlace(): void {

		$eAccount = $this->createAccount();
		$getCell = fn(): ?\Dom\Element => $this->getPhoneDocument($this->renderList('2026'))->querySelector('#'.AccountUi::getCellId($eAccount, 'journalCode'));

		$this->assertEquals('Ventes', $this->getPhoneText($getCell()?->querySelector('.util-quick')), 'le journal, qui se touche');

		// Sans build() : le décor vide le journal, comme l'écran le permet
		Account::model()->update($eAccount, ['journalCode' => new \journal\JournalCode()]);

		$this->assertEquals(['', 1], [$this->getPhoneText($getCell()), $getCell()?->querySelectorAll('.util-quick svg')->length], 'le « + »');

		// Sans build() : l'écran n'offre pas de masquer un compte
		Account::model()->update($eAccount, ['visible' => FALSE]);

		$this->assertEquals(NULL, $getCell(), 'rien sur un compte masqué');

	}

	/** Le taux repris du compte de TVA porte la baguette, le taux propre du compte non. Sans compte de TVA, le taux dit seul qu'il est de TVA. */
	public function testTheVatRateSaysWhereItComesFrom(): void {

		$eAccount = $this->createAccount();

		foreach([
			'le taux du compte de TVA' => [[], ['TVA 44571', '20 %'], 1],
			'le taux du compte' => [['vatRate' => 5.5], ['TVA 44571', '5,5 %'], 0],
			'un taux sans compte de TVA' => [['vatClass' => NULL], ['TVA 5,5 %'], 0],
			'ni compte ni taux' => [['vatRate' => NULL], [], 0],
		] as $name => [$update, $expected, $icons]) {

			// Sans build() : le décor pose un état que porte le plan livré, sa validation n'est pas en question
			if($update !== []) {
				Account::model()->update($eAccount, $update);
			}

			$row = $this->getRow($this->getPhoneDocument($this->renderList('2026')), $eAccount);

			$this->assertEquals($expected, array_slice($this->getValues($row), 3, -1), $name);
			$this->assertEquals($icons, $row->querySelectorAll('#'.AccountUi::getCellId($eAccount, 'vatRate').' svg')->length, $name.' : la baguette');

		}

	}

	/** Le rang corrigé sur place se lit comme le rang rechargé : la valeur neuve parait, et le point qui la sépare des autres suit. */
	public function testARateSetInPlaceShowsAtOnce(): void {

		$eAccount = $this->createAccount();
		$eThirdParty = $this->createThirdParty();

		// L'écran poste la place du taux dans la grille de la zone
		$place = array_search(5.5, \product\ProductSetting::getVatRates($this->eStructure));

		foreach([
			'seul' => [new \thirdParty\ThirdParty(), FALSE],
			'après un tiers' => [$eThirdParty, FALSE],
			'entre un tiers et des produits' => [$eThirdParty, TRUE],
		] as $name => [$eThirdPartyAccount, $hasProduct]) {

			// Sans build() : le décor retire le compte de TVA et le taux, que le geste pose ensuite
			Account::model()->update($eAccount, ['vatClass' => NULL, 'vatRate' => NULL, 'thirdParty' => $eThirdPartyAccount]);

			if($hasProduct) {
				$this->createProduct(NULL, self::CLASS_CUSTOM);
			}

			$html = $this->renderList('2026');

			$this->assertEquals(FALSE, in_array('TVA 5,5 %', $this->getValues($this->getRow($this->getPhoneDocument($html), $eAccount)), TRUE), $name.' : aucun taux avant');

			$repainted = $this->getServedDocument($html);
			$this->repaint($repainted, $this->getQuickInstructions($eAccount, 'vatRate', (string)$place));

			$row = $this->getRow($this->getPhoneDocument($repainted->body->innerHTML), $eAccount);
			$rowReloaded = $this->getRow($this->getPhoneDocument($this->renderList('2026')), $eAccount);

			$this->assertEquals(TRUE, in_array('TVA 5,5 %', $this->getValues($row), TRUE), $name.' : le taux parait');
			$this->assertEquals(implode(' ; ', array_diff($this->getAttributes($rowReloaded), $this->getAttributes($row))), implode(' ; ', array_diff($this->getAttributes($row), $this->getAttributes($rowReloaded))), $name.' : le rang se lit comme rechargé');

		}

	}

	/** Le taux saisi sur place remplace la baguette sans rechargement, et le rang se lit comme rechargé. */
	public function testARateReplacesTheInheritedOne(): void {

		$eAccount = $this->createAccount();

		// Sans build() : le tiers vient d'être créé ici, son appartenance à la structure n'est pas en question
		Account::model()->update($eAccount, ['thirdParty' => $this->createThirdParty()]);

		$this->createProduct(NULL, self::CLASS_CUSTOM);

		$html = $this->renderList('2026');

		$this->assertEquals('20 %', $this->getValues($this->getRow($this->getPhoneDocument($html), $eAccount))[5] ?? NULL, 'le taux du compte de TVA, avant');

		// L'écran poste la place du taux dans la grille de la zone
		$place = array_search(5.5, \product\ProductSetting::getVatRates($this->eStructure));

		$document = $this->getServedDocument($html);
		$this->repaint($document, $this->getQuickInstructions($eAccount, 'vatRate', (string)$place));

		$row = $this->getRow($this->getPhoneDocument($document->body->innerHTML), $eAccount);
		$rowReloaded = $this->getRow($this->getPhoneDocument($this->renderList('2026')), $eAccount);

		$this->assertEquals('5,5 %', $this->getValues($row)[5] ?? NULL, 'le taux saisi');
		$this->assertEquals(0, $row->querySelectorAll('#'.AccountUi::getCellId($eAccount, 'vatRate').' svg')->length, 'sans la baguette');
		$this->assertEquals($this->getValues($rowReloaded), $this->getValues($row), 'le rang se lit comme rechargé');

	}

	/** L'onglet ouvert décide du nombre montré et du journal qu'il ouvre. Dès 576 px, les deux exercices les plus récents reviennent, le bureau les garde. */
	public function testTheOperationsAreThoseOfTheOpenTab(): void {

		foreach(['2027' => 2, '2026' => 1, '2025' => 3] as $year => $count) {
			$this->createOperations((string)$year, $count, self::CLASS_SHIPPED);
		}

		$expectedWide = [
			'2027' => '2 opérations · 1 opération en 2026',
			'2026' => '1 opération · 2 opérations en 2027',
			'2025' => '2 opérations en 2027 · 1 opération en 2026',
		];

		foreach([
			'2027' => ['2' => '2027'],
			'2026' => ['1' => '2026'],
			'2025' => [],
		] as $year => $expected) {

			$html = $this->renderList((string)$year);
			$eAccount = $this->getShipped((string)$year);

			$expected = array_map(fn(string $yearExpected) => $this->getJournalUrl($yearExpected), $expected);

			$this->assertEquals($expected, $this->getLinks($this->getRow($this->getPhoneDocument($html), $eAccount), '/livre-journal'), 'onglet '.$year.' : au téléphone');
			$this->assertEquals([2 => $this->getJournalUrl('2027'), 1 => $this->getJournalUrl('2026')], $this->getLinks($this->getRow($this->getDesktopDocument($html), $eAccount), '/livre-journal'), 'onglet '.$year.' : au bureau');
			$this->assertEquals($expectedWide[(string)$year], $this->normalize($this->getPhoneText($this->getRow($this->getWidePhoneDocument($html), $eAccount)->querySelector('td.util-table-stack-second-end'))), 'onglet '.$year.' : de 576 à 767 px, l\'année nomme chaque autre exercice');
			$this->assertEquals([2 => $this->getJournalUrl('2027'), 1 => $this->getJournalUrl('2026')], array_replace([2 => NULL, 1 => NULL], $this->getLinks($this->getRow($this->getWidePhoneDocument($html), $eAccount), '/livre-journal')), 'onglet '.$year.' : de 576 à 767 px, chacun ouvre son journal');

		}

	}

	public function testTheOperationsAreCountedInWords(): void {

		$eAccount = $this->createAccount();

		foreach([1 => '1 opération', 2 => '2 opérations'] as $total => $expected) {

			$this->createOperations('2026', 1);

			$this->assertTrue(in_array($expected, $this->getLine('2026', $eAccount), TRUE), $total.' : '.$expected);

		}

	}

	public function testTheProductsAndTheThirdPartyAreNamed(): void {

		$eAccount = $this->createAccount();
		$eThirdParty = $this->createThirdParty();

		// Sans build() : le tiers vient d'être créé ici, son appartenance à la structure n'est pas en question
		Account::model()->update($eAccount, ['thirdParty' => $eThirdParty]);

		$this->createProduct(self::CLASS_CUSTOM, self::CLASS_CUSTOM);
		$this->createProduct(NULL, self::CLASS_CUSTOM);

		$row = $this->getRow($this->getPhoneDocument($this->renderList('2026')), $eAccount);

		$this->assertEquals([self::CLASS_CUSTOM, 'Ventes de testEmployé en comptabilité', 'Ventes', 'Tiers de test', 'TVA 44571', '20 %', 'Produits pour particuliers 2', 'Produits pour professionnels 1'], $this->getValues($row), 'le tiers, puis les produits de chaque clientèle, et plus d\'interrupteur');
		$this->assertEquals(1, $row->querySelectorAll('a[href*="/thirdParty/:view"][href$="&id='.$eThirdParty['id'].'"]')->length, 'le tiers s\'ouvre');
		$this->assertEquals([1, 1], [$row->querySelectorAll('a[href$="?privateAccountNumber='.self::CLASS_CUSTOM.'"]')->length, $row->querySelectorAll('a[href$="?proAccountNumber='.self::CLASS_CUSTOM.'"]')->length], 'chaque nombre mène à ses produits');

		$dots = array_map(fn($cell) => $this->normalize($this->getPhoneText($cell)), iterator_to_array($row->querySelectorAll('.util-table-stack-dot'), FALSE));

		$this->assertEquals(['Tiers de test', '44571', '20 %', '2'], $dots, 'un point sépare les valeurs, et aucun ne suit la dernière');

		$line = implode(' ', $this->getLine('2026', $this->getShipped('2026')));

		$this->assertEquals(FALSE, str_contains($line, 'Produits') or str_contains($line, 'Tiers'), 'un compte qui n\'en a pas ne les nomme pas : '.$line);

	}

	public function testTheSwitchShowsWhereItSaysSomething(): void {

		$eAccount = $this->createAccount();

		$eAccountPlain = $this->getShipped('2026');
		$eAccountInactive = Account::model()
			->select(['id'])
			->whereFinancialYear($this->financialYearByYear('2026'))
			->whereCustom(FALSE)
			->whereStatus(Account::ACTIVE)
			->whereVisible(TRUE)
			->whereClass('!=', self::CLASS_SHIPPED)
			->sort(['class' => SORT_DESC])
			->getCollection(0, 1)
			->first();

		// Sans build() : l'écran n'éteint pas un compte livré, un état que porte le plan livré
		Account::model()->update($eAccountInactive, ['status' => Account::INACTIVE]);

		$check = function(string $name, Account $eAccountShown, int $count): void {

			$html = $this->renderList('2026');

			$this->assertEquals($count, $this->getRow($this->getPhoneDocument($html), $eAccountShown)->querySelectorAll('button[post-status]')->length, 'au téléphone, l\'interrupteur d\'un compte '.$name);
			$this->assertEquals(1, $this->getRow($this->getDesktopDocument($html), $eAccountShown)->querySelectorAll('button[post-status]')->length, 'au bureau, l\'interrupteur d\'un compte '.$name);

		};

		$check('ajouté', $eAccount, 1);
		$check('livré et inactif', $eAccountInactive, 1);
		$check('livré et actif', $eAccountPlain, 0);

		$this->createOperations('2026', 1);

		$check('ajouté puis employé', $eAccount, 0);

	}

	public function testAClosedExerciseOffersNoGesture(): void {

		$this->assertFalse($this->financialYearByYear('2025')->acceptAccountingWrite(), 'contrôle du décor : 2025 est clos');

		foreach(['2025' => FALSE, '2026' => TRUE] as $year => $writable) {

			$html = $this->renderList((string)$year);
			$document = $this->getPhoneDocument($html);
			$row = $this->getRow($document, $this->getShipped((string)$year));

			$this->assertEquals(self::CLASS_SHIPPED, $this->getValues($row)[0] ?? NULL, $year.' : le numéro se lit');

			foreach([
				'l\'entrée vers la modification' => 'a[href*="/account/:update"]',
				'la case' => '[name="batch[]"]',
				'l\'appui long' => '[data-list-press]',
				'la correction sur place' => '#account-list .util-quick',
			] as $name => $selector) {
				$this->assertEquals($writable, $document->querySelector($selector) !== NULL, $year.' : '.$name);
			}

			// La barre est cachée tant que rien n'est coché : sa présence se lit sur la page servie
			$this->assertEquals($writable, $this->getServedDocument($html)->querySelector('#batch-journal') !== NULL, $year.' : la barre');

		}

	}

	/** La case de tête du bureau est cachée au téléphone : la barre de sélection porte la sienne, et le bureau garde la sienne seule. */
	public function testAllTheAccountsAreSelectedFromTheBar(): void {

		$html = $this->renderList('2026');

		// La barre est cachée tant que rien n'est coché : elle se lit ouverte, par ce qu'elle contient
		$bar = $this->getServedDocument($html)->getElementById('batch-journal')->innerHTML;

		foreach([
			'téléphone' => [$this->getPhoneDocument($bar), $this->getPhoneDocument($html), 1, 0],
			'bureau' => [$this->getDesktopDocument($bar), $this->getDesktopDocument($html), 0, 1],
		] as $name => [$documentBar, $document, $countBar, $countHead]) {

			$this->assertEquals($countBar, $documentBar->querySelectorAll('input[type="checkbox"]')->length, $name.' : la case de la barre');
			$this->assertEquals($countHead, $document->querySelectorAll('#account-list > thead input[type="checkbox"]')->length, $name.' : la case de tête');

		}

	}

	/** « Tout sélectionner » coche chaque compte de la liste et rien d'autre, la case de tête compterait pour un compte de plus. */
	public function testTheBarSelectsEveryAccountAndOpensItself(): void {

		$document = $this->getServedDocument($this->renderList('2026'));
		$checkbox = $document->querySelector('#batch-journal input[type="checkbox"]');

		$expected = array_map(fn(\Dom\Element $row) => substr($row->id, strlen('account-')), iterator_to_array($document->querySelectorAll('#account-list > tbody > tr')));

		$this->assertTrue(count($expected) > 100, 'contrôle du décor : le plan entier, '.count($expected).' comptes');

		foreach([TRUE, FALSE] as $checked) {

			$call = $this->touch($checkbox->getAttribute('oninput'), $checked);
			$fields = $document->querySelector($call['fields']['zone'])?->querySelectorAll($call['fields']['field']) ?? [];

			$this->assertEquals($expected, array_map(fn(\Dom\Element $field) => $field->getAttribute('value'), iterator_to_array($fields)), ($checked ? 'coche' : 'décoche').' chaque compte');
			$this->assertEquals($checked, $call['fields']['checked'], ($checked ? 'coche' : 'décoche').' : l\'état que prennent les comptes');
			$this->assertEquals('#batch-journal', $call['batch'], 'la barre relit sa sélection');

		}

	}

	/** Le numéro du compte de TVA mène à sa ligne, et ne fait rien quand une recherche l'a ôté de la liste. */
	public function testTheVatAccountIsReachedWhereItIsListed(): void {

		$eAccount = $this->createAccount();

		foreach([1 => [], 0 => ['classPrefix' => self::CLASS_CUSTOM]] as $isListed => $search) {

			$document = $this->getPhoneDocument($this->renderList('2026', $search));
			$jump = $this->getRow($document, $eAccount)->querySelector('a[data-account]');

			$this->assertEquals(AccountSetting::VAT_SELL_CLASS_ACCOUNT, $jump?->getAttribute('data-account'), 'le saut vise le compte de TVA');
			$this->assertEquals($isListed, $document->querySelectorAll('#account-list tr[name="account-'.AccountSetting::VAT_SELL_CLASS_ACCOUNT.'"]')->length, 'contrôle du décor : la ligne du compte de TVA');
			$this->assertEquals(['error' => NULL, 'highlighted' => (bool)$isListed], $this->jump((bool)$isListed), $isListed ? 'sa ligne se colore' : 'sans sa ligne, rien ne casse');

		}

	}

	public function testBothBooksReadTheSameRow(): void {

		$eAccount = $this->createAccount();

		$this->eachAccountingMode(function(string $accountingMode) use($eAccount) {

			$this->applyRegime($this->financialYearByYear('2026'), $accountingMode, TRUE);

			$html = $this->renderList('2026');

			$this->assertEquals($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS, str_contains($html, 'tenu avec un livre des recettes'), $accountingMode.' : la page dit les comptes que reçoit le livre');
			$this->assertEquals([self::CLASS_CUSTOM, 'Ventes de test', 'Ventes', 'TVA 44571', '20 %'], array_slice($this->getValues($this->getRow($this->getPhoneDocument($html), $eAccount)), 0, 5), $accountingMode.' : la ligne du compte');

		});

	}

	public function testTheDesktopKeepsItsColumns(): void {

		$eAccount = $this->createAccount();

		$this->createOperations('2027', 3);
		$this->createOperations('2026', 2);

		$document = $this->getDesktopDocument($this->renderList('2026'));

		$this->assertEquals(['Numéro de compte', 'Libellé', 'Journal', 'TVA', 'Opérations', 'Activé', 'Compte', 'Taux'], array_slice($this->getPhoneHead($document), 0, 8), 'la tête du bureau');
		$this->assertEquals(2, count(array_slice($this->getPhoneHead($document), 8)), 'une colonne pour chacun des deux exercices');

		$cells = array_map(fn(\Dom\Element $cell) => $this->normalize($this->getPhoneText($cell)), iterator_to_array($this->getRow($document, $eAccount)->querySelectorAll('td')));

		$this->assertEquals([self::CLASS_CUSTOM, 'Ventes de testEmployé en comptabilité', 'Ventes', '44571', '20 %', '3', '2'], array_slice($cells, 1, 7), 'le numéro, le libellé, le journal, la TVA et les opérations de deux exercices');

	}

	private function renderList(string $year, array $search = []): string {

		$thrown = $this->replayPage('account/index', 'index', 'GET', $this->getAdmin(), [
			'structure' => (string)static::STRUCTURE,
			'financialYear' => (string)$this->financialYearByYear($year)['id'],
		] + $search, rethrow: TRUE);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le plan de '.$year.' s\'ouvre : '.get_class($thrown).' '.$thrown->getMessage()) === FALSE) {
			return '';
		}

		// Le rejeu rend sa session en sortant, et la vue lit les droits de la personne : les gestes ne s'écrivent que sous elle
		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getAdmin());

		try {
			return $this->renderReplayed($thrown, 'account/index', 'index');
		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

	/** Les instructions que reçoit le navigateur après la correction de `$property` sur place. */
	private function getQuickInstructions(Account $eAccount, string $property, string $value): array {

		$thrown = $this->replayPage('@module/account/Account/doQuick', NULL, 'POST', $this->getAdmin(), [
			'id' => (string)$eAccount['id'],
			'property' => $property,
			$property => $value,
		], ['structure' => (string)static::STRUCTURE], rethrow: TRUE);

		if($this->assertTrue($thrown instanceof \ViewAction, $property.' se corrige sur place : '.get_class($thrown).' '.$thrown->getMessage()) === FALSE) {
			return [];
		}

		$view = $this->getView('account/index', 'doQuick');
		$template = new \AjaxTemplate();

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown), $template);

		return $template->formatInstructions();

	}

	/** Le document après ces instructions, comme `ajax.js` les joue. */
	private function repaint(\Dom\HTMLDocument $document, array $instructions): void {

		foreach($instructions as $instruction) {

			if(in_array($instruction[0], ['qs', 'qsa']) === FALSE) {
				continue;
			}

			foreach($document->querySelectorAll($instruction[1]) as $node) {
				foreach($instruction[2] as [$name, $arguments]) {

					match($name) {
						'innerHtml' => $node->innerHTML = $arguments[0],
						'setAttribute' => $node->setAttribute(...$arguments),
						'removeAttribute' => $node->removeAttribute(...$arguments),
					};

				}
			}

		}

	}

	/** @return list<string> Les classes et le libellé de chaque cellule que le téléphone montre */
	private function getAttributes(\Dom\Element $row): array {

		$attributes = [];

		foreach($row->querySelectorAll('td') as $cell) {
			$attributes[] = $cell->id.' | '.$cell->className.' | '.$cell->getAttribute('data-label');
		}

		return $attributes;

	}

	/** Ce que fait une case touchée, par le script qu'elle porte et `settings.js` tel quel : la zone et les cases qu'elle vise, puis la barre relue. */
	private function touch(string $handler, bool $checked): array {

		return $this->evalNode('
			const vm = require("vm");
			const call = {fields: null, batch: null};

			const context = vm.createContext({
				document: {qs: selector => selector},
				CheckboxField: {all: (zone, checked, field) => { call.fields = {zone, checked, field}; }},
				Batch: {changeSelection: batch => { call.batch = batch; }}
			});

			vm.runInContext(require("fs").readFileSync('.json_encode(__DIR__.'/../static/js/settings.js').', "utf8") +";globalThis.AccountSettings = AccountSettings;", context);
			vm.runInContext("(function() { "+ '.json_encode($handler).' +" })", context).call({checked: '.json_encode($checked).'});

			process.stdout.write(JSON.stringify(call));
		') ?? throw new \Exception('The checkbox script did not run');

	}

	private function getAdmin(): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f1.admin@example.org')
			->get();

	}

	private function getRow(\Dom\HTMLDocument $document, Account $eAccount): \Dom\Element {
		return $document->querySelector('#account-'.$eAccount['id']) ?? throw new \Exception('Account '.$eAccount['id'].' has no row');
	}

	/** @return array<int|string, string> Le texte de chaque lien vers `$path`, et son adresse */
	private function getLinks(\Dom\Element $row, string $path): array {

		$links = [];

		foreach($row->querySelectorAll('a[href*="'.$path.'"]') as $link) {
			$links[$this->getPhoneText($link)] = $link->getAttribute('href');
		}

		return $links;

	}

	/** La page de 576 à 767 px : des cartes, comme au téléphone, avec ce que `hide-xs-down` ne retire que sous 576 px. */
	private function getWidePhoneDocument(string $html): \Dom\HTMLDocument {
		return $this->getPhoneDocument(str_replace('hide-xs-down', '', $html));
	}

	private function getShipped(string $year, string $class = self::CLASS_SHIPPED): Account {

		return Account::model()
			->select(['id'])
			->whereFinancialYear($this->financialYearByYear($year))
			->whereClass($class)
			->get();

	}

	private function getJournalUrl(string $year, string $class = self::CLASS_SHIPPED): string {
		return \structure\StructureUi::urlJournal($this->eStructure, $this->financialYearByYear($year)).'/livre-journal?accountLabel='.$class;
	}

	/** @return list<string> Les valeurs d'un compte telles que le téléphone les lit */
	private function getLine(string $year, Account $eAccount): array {
		return $this->getValues($this->getRow($this->getPhoneDocument($this->renderList($year)), $eAccount));
	}

	/** @return list<string> Chaque valeur du rang, avec le libellé et l'unité que le téléphone écrit autour d'elle */
	private function getValues(\Dom\Element $row): array {

		$values = [];

		foreach($row->querySelectorAll('td') as $cell) {

			$text = $this->normalize($this->getPhoneText($cell));

			if($text !== '') {
				$values[] = trim($cell->getAttribute('data-label').' '.$text.' '.$cell->getAttribute('data-unit'));
			}

		}

		return $values;

	}

	/** Ce que fait le saut vers un compte par `settings.js` tel quel : l'erreur qu'il lève, et la ligne colorée ou non. */
	private function jump(bool $isListed): array {

		return $this->evalNode('
			const vm = require("vm");
			const result = {error: null, highlighted: false};
			const box = {getBoundingClientRect: () => ({top: 0}), scrollHeight: 0, clientHeight: 0, firstParent: () => box};
			const row = {getBoundingClientRect: () => ({top: 0}), classList: {add: () => { result.highlighted = true; }}};

			const context = vm.createContext({
				CSS: {escape: value => value},
				window: {scrollTo: () => {}},
				qs: selector => selector.startsWith("tr[name=") ? '.json_encode($isListed).' ? row : null : (selector.endsWith(".row-highlight") ? null : box)
			});

			vm.runInContext(require("fs").readFileSync('.json_encode(__DIR__.'/../static/js/settings.js').', "utf8") +";globalThis.AccountSettings = AccountSettings;", context);

			try {
				context.AccountSettings.scrollTo({dataset: {account: "44571"}});
			} catch(error) {
				result.error = error.message;
			}

			process.stdout.write(JSON.stringify(result));
		') ?? throw new \Exception('The jump script did not run');

	}

	private function createThirdParty(): \thirdParty\ThirdParty {

		$eThirdParty = new \thirdParty\ThirdParty();
		$eThirdParty->build(['name'], ['name' => 'Tiers de test']);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		return $eThirdParty;

	}

	private function createProduct(?string $pro, ?string $private): void {

		// Sans build() : seuls les comptes du produit comptent ici
		$eProduct = new \product\Product([
			'name' => 'Produit de test',
			'profile' => \product\Product::OTHER,
			'structure' => $this->eStructure,
			'vat' => 1,
			'organic' => \product\Product::NO,
			'qualities' => new \Set(),
			'proAccountNumber' => $pro,
			'privateAccountNumber' => $private,
			'status' => \product\Product::ACTIVE,
		]);

		\product\Product::model()->insert($eProduct);

		// Un compte porté par un produit est employé, ce que `AccountLib::getUsed()` garde le temps du processus
		AccountLib::emptyCache($this->eStructure, $this->financialYearByYear('2026'));

	}

	private function normalize(string $text): string {
		return preg_replace('/[\x{00A0}\x{202F}]/u', ' ', $text);
	}

	private function createAccount(): Account {

		$eFinancialYear = $this->financialYearByYear('2026');

		// Le compte n'a pas de taux à lui : la ligne lit celui de son compte de TVA
		Account::model()
			->whereClass(AccountSetting::VAT_SELL_CLASS_ACCOUNT)
			->update(['vatRate' => 20.0]);

		// Sans build() : le décor fixe lui-même le numéro, le journal et le compte de TVA, dont build() n'aurait vérifié que la forme
		AccountLib::create(new Account([
			'financialYear' => $eFinancialYear,
			'class' => self::CLASS_CUSTOM,
			'description' => 'Ventes de test',
			'visible' => TRUE,
			'custom' => TRUE,
			'status' => Account::ACTIVE,
			'incomeCategory' => NULL,
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_SELL),
			'vatClass' => AccountSetting::VAT_SELL_CLASS_ACCOUNT,
			// SPECIAL(user) ne se peuple pas hors session web
			'createdBy' => $this->getAdmin(),
		]));

		return Account::model()
			->select(Account::getSelection())
			->whereFinancialYear($eFinancialYear)
			->whereClass(self::CLASS_CUSTOM)
			->get();

	}

	private function createOperations(string $year, int $count, string $class = self::CLASS_CUSTOM): void {

		foreach(range(1, $count) as $number) {

			// Sans build() : 2025 est clos, aucun formulaire n'y écrit, et le nombre d'écritures seul compte ici
			$eOperation = new \journal\Operation([
				'financialYear' => $this->financialYearByYear($year),
				'date' => $year.'-08-07',
				'occurredAt' => $year.'-08-07',
				'accountNumber' => $class,
				'accountLabel' => AccountLabelLib::pad($class),
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
				'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
				'description' => 'Écriture de test',
				'type' => \journal\Operation::CREDIT,
				'amount' => 10.0 * $number,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

		// `AccountLib::getUsed()` garde les comptes employés le temps du processus
		AccountLib::emptyCache($this->eStructure, $this->financialYearByYear($year));

	}

}
?>
