<?php
namespace journal;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Sans TVA, `POST` et `PUT pattern` répondaient 2xx en écartant le taux, la part déduite et la règle de TVA d'une ligne :
 * null à la création, l'ancienne valeur à la modification. Chacun est maintenant refusé sous son nom, avec le numéro de
 * la ligne.
 *
 * Une trame lue puis renvoyée passe et ne change rien, même quand elle a été écrite du temps où la structure avait la
 * TVA. Quand une ligne change de compte, ses valeurs se refusent comme des valeurs neuves.
 *
 * Un tiers et une ligne se nomment par leur identifiant : une valeur d'une autre forme retirait les tiers de la trame,
 * en rattachait un autre ou réécrivait une ligne, derrière un 2xx. Une ligne illisible, une clé inconnue ou l'identifiant
 * d'une ligne que la trame ne porte pas refuse tout l'envoi : la ligne visée disparaissait, ou se recréait à côté.
 *
 * Le corps que rend la lecture n'a ni `linesList` ni `thirdPartiesList` : renvoyé tel quel, il laisse les lignes et les
 * tiers en place. Une liste envoyée remplace, et la création exige toujours les deux.
 *
 * Structure F1 du décor : 2026 ouvert.
 *
 * Lancement : dev/test package=journal file=PatternReplacedApi
 */
class PatternReplacedApiTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const NOW = '2026-06-15 12:00:00';

	const ACCOUNT = '60614';
	const ACCOUNT_OTHER = '6241';
	const ACCOUNT_EXEMPT = '627';

	/** Une TVA que la ligne accepte quand la structure en a une, sur les deux premiers comptes. */
	const VAT = ['vatRate' => 20.0, 'vatCoefficient' => 100.0, 'vatRule' => PatternLine::VAT_STD_DEDUCTIBLE];

	/** Une autre, que la ligne accepte aussi. */
	const VAT_OTHER = ['vatRate' => 5.5, 'vatCoefficient' => 80.0, 'vatRule' => PatternLine::VAT_STD];

	const WITHOUT_VAT = ['vatRate' => NULL, 'vatCoefficient' => NULL, 'vatRule' => NULL];

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

	}

	/** Le rollback défait la base, pas la mémoire : les réglages de la structure s'y gardent. */
	public function tearDown(): void {

		parent::tearDown();

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** L'assujettissement se garde en mémoire, et l'exercice connecté est celui que l'API prend. */
	protected function setRegime(string $accountingMode, bool $hasVat): void {

		parent::setRegime($accountingMode, $hasVat);

		\structure\ConfigurationLib::forget($this->eStructure);
		\structure\StructureLib::loadAccountingApi(\structure\Structure::getConnected());

	}

	/** Le cas joué sous les deux tenues d'une structure sans TVA. */
	private function eachWithoutVat(\Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario) {

			if($hasVat === FALSE) {
				$scenario($accountingMode, self::getRegimeLabel($accountingMode, $hasVat));
			}

		});

	}

	private function getLine(array $values = [], string $accountNumber = self::ACCOUNT): array {

		return $values + [
			'accountNumber' => $accountNumber,
			'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
			'description' => 'Ligne de '.$accountNumber,
			'type' => PatternLine::DEBIT,
			'amountMode' => PatternLine::FULL,
			'amountValue' => NULL,
			'amountFixed' => NULL,
		] + self::WITHOUT_VAT;

	}

	/** Deux lignes qui couvrent le montant, la première à quarante pour cent. */
	private function getLines(array $first, array $second): array {

		return [
			$this->getLine($first + ['amountMode' => PatternLine::PERCENTAGE, 'amountValue' => 40.0]),
			$this->getLine($second + ['amountMode' => PatternLine::REMAINING], self::ACCOUNT_OTHER),
		];

	}

	private function getBody(array $lines): array {

		return [
			'name' => 'TEST API valeur écartée',
			'document' => NULL,
			'privateShare' => NULL,
			'privateAccountNumber' => NULL,
			'privateAccountLabel' => NULL,
			'thirdPartiesList' => [],
			'linesList' => $lines,
		];

	}

	private function post(array $lines): array {
		return $this->callApi('POST', 'pattern', $this->getBody($lines));
	}

	private function read(int $id): array {

		$response = $this->callApi('GET', 'pattern/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'la trame se lit');

		return $response['body'];

	}

	/** Le corps lu, ses deux listes sous leur nom d'écriture. */
	private static function getRead(array $read): array {

		$body = array_diff_key($read, ['id' => TRUE, 'lines' => TRUE, 'thirdParties' => TRUE]);

		return $body + ['linesList' => $read['lines'], 'thirdPartiesList' => $read['thirdParties']];

	}

	private function put(array $read, array $lines): array {
		return $this->callApi('PUT', 'pattern/{id}', ['linesList' => $lines] + self::getRead($read), ['id' => $read['id']]);
	}

	private function create(array $lines, string $label): array {

		$response = $this->post($lines);

		$this->assertEquals(201, $response['status'], $label.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		return $this->read($response['body']['id']);

	}

	/** Une trame dont les deux lignes portent de la TVA, dans une structure qui ne l'a plus. */
	private function createBeforeWithoutVat(string $accountingMode, string $label): array {

		$this->setRegime($accountingMode, TRUE);

		$read = $this->create($this->getLines(self::VAT, self::VAT), $label.'la trame écrite avec la TVA');

		$this->assertEquals([self::VAT, self::VAT], self::getVat($read), $label.'la trame porte sa TVA');

		$this->setRegime($accountingMode, FALSE);

		return $read;

	}

	/** Le taux, la part déduite et la règle de chaque ligne. */
	private static function getVat(array $read): array {
		return array_map(fn(array $line) => array_intersect_key($line, self::WITHOUT_VAT), $read['lines']);
	}

	/**
	 * Les seuls refus de la réponse, un par champ et par ligne, chacun avec le numéro de sa ligne.
	 *
	 * @param array<array{0: string, 1: int}> $expected
	 */
	private function assertUnavailable(array $expected, array $response, string $label): void {

		$label .= ' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE);

		$this->assertEquals(400, $response['status'], $label);

		$this->assertEquals(
			array_map(fn(array $refusal) => 'PatternLine::'.$refusal[0].'.unavailable', $expected),
			array_column($response['body'], 'code'),
			$label
		);

		foreach($expected as $position => [, $line]) {

			$message = $response['body'][$position]['message'] ?? '';

			$this->assertTrue(str_contains($message, 'à la ligne '.$line.'.') and str_ends_with($message, 'Envoyez null.'), $label.', le message nomme la ligne '.$line);

		}

	}

	private function assertRead(array $expected, string $label): void {
		$this->assertEquals($expected, $this->read($expected['id']), $label);
	}

	public function testEachRegimeCreate(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			if($hasVat) {

				// Une part de TVA non déduite demande sa ligne de complément
				foreach([
					[self::VAT, []],
					[self::VAT_OTHER, [$this->getLine(['amountMode' => PatternLine::VAT_COMPLEMENT])]]
				] as [$vat, $complement]) {
					$this->assertEquals($vat, self::getVat($this->create([$this->getLine($vat), ...$complement], $regime.'la TVA de la ligne'))[0], $regime.'la TVA envoyée se relit');
				}

				return;

			}

			// Un taux nul ne vaut pas null : il dit que la ligne n'a pas de TVA, et null qu'elle prend le taux du compte
			$refused = [
				['vatRate' => 20.0], ['vatRate' => 0], ['vatRate' => '20'],
				['vatCoefficient' => 100.0], ['vatCoefficient' => 0],
				['vatRule' => PatternLine::VAT_STD_DEDUCTIBLE], ['vatRule' => PatternLine::VAT_HC],
			];

			foreach($refused as $values) {

				$label = $regime.json_encode($values);
				$patterns = Pattern::model()->count();

				$this->assertUnavailable([[array_key_first($values), 1]], $this->post([$this->getLine($values)]), $label);
				$this->assertUnavailable([[array_key_first($values), 2]], $this->post($this->getLines([], $values)), $label.' sur la seconde ligne');
				$this->assertEquals($patterns, Pattern::model()->count(), $label.', aucune trame créée');

			}

			$this->assertEquals([self::WITHOUT_VAT, self::WITHOUT_VAT], self::getVat($this->create($this->getLines([], []), $regime.'null, que le message conseille')), $regime.'une ligne neuve n\'a pas de TVA');

			// Une clé absente vaut null
			$this->create([array_diff_key($this->getLine(), self::WITHOUT_VAT)], $regime.'les trois clés absentes');

		});

	}

	/** Un client qui envoie dix lignes lit chaque refus en une fois. */
	public function testEachRefusalNamesItsLine(): void {

		$this->eachWithoutVat(function(string $accountingMode, string $regime) {

			$this->setRegime($accountingMode, FALSE);

			$lines = [];

			for($line = 1; $line <= 10; $line++) {
				$lines[] = $this->getLine(['amountMode' => PatternLine::PERCENTAGE, 'amountValue' => 10.0] + match($line) {
					3 => self::VAT,
					10 => ['vatRate' => 5.5],
					default => []
				});
			}

			$this->assertUnavailable([['vatRate', 3], ['vatCoefficient', 3], ['vatRule', 3], ['vatRate', 10]], $this->post($lines), $regime.'dix lignes dont deux avec de la TVA');

			// Une ligne refusée aussi pour une autre raison dit tout, et ne décale pas le numéro des suivantes
			$lines[2]['type'] = 'inconnu';

			$response = $this->post($lines);

			$this->assertEquals(400, $response['status'], $regime.'la troisième ligne a un sens inconnu');
			$this->assertEquals(
				['PatternLine::type.check', 'PatternLine::vatRate.unavailable', 'PatternLine::vatCoefficient.unavailable', 'PatternLine::vatRule.unavailable', 'PatternLine::vatRate.unavailable'],
				array_column($response['body'], 'code'),
				$regime.'tous les refus sont rendus ensemble'
			);
			$this->assertTrue(str_contains($response['body'][4]['message'], 'à la ligne 10.'), $regime.'la dixième ligne garde son numéro');

		});

	}

	/** Une valeur d'un autre type n'est pas la valeur enregistrée, même sur une ligne qui en a une. */
	public function testWrongTypesAreRefused(): void {

		$this->eachWithoutVat(function(string $accountingMode, string $regime) {

			$read = $this->createBeforeWithoutVat($accountingMode, $regime);

			foreach([['x'], [20.0], [], 'x', TRUE, FALSE, 'inconnu'] as $value) {

				foreach(array_keys(self::WITHOUT_VAT) as $property) {

					$label = $regime.$property.' à '.json_encode($value);
					$warnings = \dev\ErrorPhpLib::countErrors();

					$this->assertUnavailable([[$property, 1]], $this->post([$this->getLine([$property => $value])]), $label.' à la création');

					$lines = $read['lines'];
					$lines[1][$property] = $value;

					$this->assertUnavailable([[$property, 2]], $this->put($read, $lines), $label.' à la modification');
					$this->assertEquals($warnings, \dev\ErrorPhpLib::countErrors(), $label.', sans avertissement');

				}

			}

			$this->assertRead($read, $regime.'la trame reste telle quelle');

			// Avec la TVA, le seul refus reste celui du type
			$this->setRegime($accountingMode, TRUE);

			foreach(array_keys(self::WITHOUT_VAT) as $property) {

				$response = $this->post([$this->getLine([$property => ['x']])]);

				$this->assertEquals([400, ['PatternLine::'.$property.'.check']], [$response['status'], array_column($response['body'], 'code')], $regime.$property.' en tableau, la TVA revenue');

			}

		});

	}

	/** La valeur envoyée se relit, ou la route la refuse : une ligne neuve n'a rien à garder. */
	public function testUpdateRefusesWhatTheLineDoesNotHold(): void {

		$this->eachWithoutVat(function(string $accountingMode, string $regime) {

			$this->setRegime($accountingMode, FALSE);

			$read = $this->create($this->getLines([], []), $regime.'une trame sans TVA');

			foreach(self::VAT as $property => $value) {

				$lines = $read['lines'];
				$lines[1][$property] = $value;

				$this->assertUnavailable([[$property, 2]], $this->put($read, $lines), $regime.$property.' sur une ligne sans TVA');

				// `properties` ne nomme que les lignes : elles se jugent de même
				$this->assertUnavailable([[$property, 2]], $this->callApi('PUT', 'pattern/{id}', ['properties' => ['linesList'], 'linesList' => $lines], ['id' => $read['id']]), $regime.$property.', les lignes seules');

			}

			$this->assertRead($read, $regime.'la trame reste telle quelle');

			$read = $this->createBeforeWithoutVat($accountingMode, $regime);

			foreach(self::VAT_OTHER as $property => $value) {

				$lines = $read['lines'];
				$lines[0][$property] = $value;

				$this->assertUnavailable([[$property, 1]], $this->put($read, $lines), $regime.$property.' à une autre valeur que celle de la ligne');

			}

			// Une ligne neuve à côté des lignes gardées
			$lines = $read['lines'];
			$lines[0]['amountValue'] = 20.0;
			$lines[] = $this->getLine(self::VAT + ['amountMode' => PatternLine::PERCENTAGE, 'amountValue' => 20.0]);

			$this->assertUnavailable([['vatRate', 3], ['vatCoefficient', 3], ['vatRule', 3]], $this->put($read, $lines), $regime.'une ligne ajoutée avec la TVA des autres');
			$this->assertRead($read, $regime.'la trame garde ses deux lignes');

		});

	}

	/** Trois envois de suite du corps lu, dans les quatre régimes. */
	public function testAReadPatternGoesBackUnchanged(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			$read = $this->createBeforeWithoutVat($accountingMode, $regime);

			$this->setRegime($accountingMode, $hasVat);

			for($time = 1; $time <= 3; $time++) {

				$response = $this->put($read, $read['lines']);

				$this->assertEquals([200, $read], [$response['status'], $response['body']], $regime.'envoi '.$time.' du corps lu');
				$this->assertRead($read, $regime.'la trame après l\'envoi '.$time);

			}

			// Le nombre écrit en texte, que l'API convertit pour chaque colonne
			$lines = $read['lines'];
			$lines[0]['vatRate'] = '20';
			$lines[1]['vatCoefficient'] = '100.00';

			$this->assertEquals([200, $read], array_values($this->put($read, $lines)), $regime.'le même nombre écrit en texte');

		});

	}

	/** Le corps brut de la lecture, dont `$changes` change une valeur. */
	private function putBrut(array $read, array $changes = []): array {
		return $this->callApi('PUT', 'pattern/{id}', $changes + $read, ['id' => $read['id']]);
	}

	/** Les lignes et les tiers de la trame, tels que la base les porte. */
	private function getStored(int $id): array {

		$ePattern = new Pattern(['id' => $id]);

		return [
			PatternLine::model()->select(PatternLine::getSelection())->wherePattern($ePattern)->sort(['id' => SORT_ASC])->getCollection()->makeArray(fn(PatternLine $ePatternLine) => json_encode($ePatternLine)),
			PatternThirdParty::model()->wherePattern($ePattern)->sort(['thirdParty' => SORT_ASC])->getColumn('thirdParty')->getIds(),
		];

	}

	/** Une trame à deux lignes et un tiers, les lignes portant de la TVA même quand la structure n'en a plus. */
	private function createWithThirdParty(string $accountingMode, bool $hasVat, string $regime): array {

		$read = $this->createBeforeWithoutVat($accountingMode, $regime);

		$this->setRegime($accountingMode, $hasVat);

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Tiers de trame '.uniqid()]);
		\thirdParty\ThirdPartyLib::create($eThirdParty); // Sans build() : il ne vérifierait que le nom, requis et unique, que uniqid() rend unique.

		$response = $this->callApi('PUT', 'pattern/{id}', ['properties' => ['thirdPartiesList'], 'thirdPartiesList' => [$eThirdParty['id']]], ['id' => $read['id']]);

		$this->assertEquals([200, [$eThirdParty['id']]], [$response['status'], $response['body']['thirdParties'] ?? NULL], $regime.'la trame du décor a un tiers');

		$read = $this->read($read['id']);

		$this->assertEquals([[self::VAT, self::VAT], FALSE, FALSE], [self::getVat($read), array_key_exists('linesList', $read), array_key_exists('thirdPartiesList', $read)], $regime.'la lecture rend les lignes et les tiers sous leur seul nom de lecture');

		return $read;

	}

	/** Relue puis renvoyée sans ses deux listes d'écriture, la trame garde ses lignes, leur TVA et ses tiers. */
	public function testTheReadBodyKeepsLinesAndThirdParties(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			$read = $this->createWithThirdParty($accountingMode, $hasVat, $regime);
			$stored = $this->getStored($read['id']);

			$this->assertEquals([2, 1], array_map(count(...), $stored), $regime.'deux lignes et un tiers en base');

			$response = $this->putBrut($read);

			$this->assertEquals([200, $read], [$response['status'], $response['body']], $regime.'le corps lu');
			$this->assertEquals($stored, $this->getStored($read['id']), $regime.'le corps lu, en base');

			$private = ['privateShare' => 30.0, 'privateAccountNumber' => '108', 'privateAccountLabel' => \account\AccountLabelLib::pad('108')];

			foreach([
				'nom' => ['name' => 'Renommée'],
				'part privée' => $private,
				'statut' => ['status' => Pattern::INACTIVE],
			] as $case => $changes) {

				$response = $this->putBrut($this->read($read['id']), $changes);

				$this->assertEquals(200, $response['status'], $regime.$case.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
				$this->assertEquals($changes, array_intersect_key($this->read($read['id']), $changes), $regime.$case.', relu');
				$this->assertEquals($stored, $this->getStored($read['id']), $regime.$case.', les lignes et les tiers en base');

			}

			// Les lignes se changent sous leur nom d'écriture : sous celui de la lecture, le changement se perdrait
			$lines = $read['lines'];
			$lines[1] = ['accountNumber' => self::ACCOUNT_EXEMPT, 'accountLabel' => \account\AccountLabelLib::pad(self::ACCOUNT_EXEMPT)] + self::WITHOUT_VAT + $lines[1];

			$response = $this->putBrut($this->read($read['id']), ['lines' => $lines]);

			$this->assertEquals([400, ['property_not_written']], [$response['status'], array_column($response['body'], 'code')], $regime.'un compte changé sous lines');
			$this->assertEquals($stored, $this->getStored($read['id']), $regime.'un compte changé sous lines, rien n\'est écrit');

			$response = $this->putBrut($this->read($read['id']), ['linesList' => $lines]);

			$this->assertEquals([200, [self::ACCOUNT, self::ACCOUNT_EXEMPT]], [$response['status'], array_column($response['body']['lines'] ?? [], 'accountNumber')], $regime.'un compte changé sous linesList : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		});

	}

	/** Une liste vide est une valeur : elle retire les tiers, et une trame sans ligne reste refusée. */
	public function testAnEmptyListIsNotAMissingOne(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			$read = $this->createWithThirdParty($accountingMode, $hasVat, $regime);
			[$lines] = $this->getStored($read['id']);

			$response = $this->putBrut($read, ['linesList' => []]);

			$this->assertEquals([400, ['Pattern::linesEmpty']], [$response['status'], array_column($response['body'], 'code')], $regime.'aucune ligne');

			$response = $this->putBrut($read, ['thirdPartiesList' => []]);

			$this->assertEquals([200, []], [$response['status'], $response['body']['thirdParties'] ?? NULL], $regime.'aucun tiers : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
			$this->assertEquals([$lines, []], $this->getStored($read['id']), $regime.'aucun tiers, les lignes restent');

		});

	}

	/** La part privée se juge avec les lignes enregistrées, que le corps lu ne porte pas sous leur nom d'écriture. */
	public function testAPrivateShareIsJudgedWithTheStoredLines(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, TRUE);

			$read = $this->create([$this->getLine(['vatRule' => PatternLine::VAT_AUTO_LIQUIDATION] + self::VAT)], $regime.'une trame autoliquidée');

			$this->setRegime($accountingMode, $hasVat);

			$response = $this->putBrut($read, ['privateShare' => 30.0, 'privateAccountNumber' => '108', 'privateAccountLabel' => \account\AccountLabelLib::pad('108')]);

			$this->assertEquals(400, $response['status'], $regime.'une part privée');
			$this->assertTrue(in_array('Pattern::privateShareWithAutoLiquidation', array_column($response['body'], 'code'), TRUE), $regime.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
			$this->assertRead($read, $regime.'la trame reste telle quelle');

			$this->assertEquals(200, $this->putBrut($read, ['name' => 'Renommée'])['status'], $regime.'son nom seul change');

		});

	}

	/** Avec null, la ligne garde sa TVA, qui resservira si la structure retrouve la TVA : c'est ce que fait l'écran. */
	public function testNullKeepsWhatTheLineHolds(): void {

		$this->eachWithoutVat(function(string $accountingMode, string $regime) {

			$read = $this->createBeforeWithoutVat($accountingMode, $regime);

			$response = $this->put($read, array_map(fn(array $line) => self::WITHOUT_VAT + $line, $read['lines']));

			$this->assertEquals([200, $read], [$response['status'], $response['body']], $regime.'null sur les trois champs');

			// Le seul nom envoyé ne juge pas les lignes
			$response = $this->callApi('PUT', 'pattern/{id}', ['properties' => ['name'], 'name' => 'Renommée'], ['id' => $read['id']]);

			$this->assertEquals([200, 'Renommée', self::getVat($read)], [$response['status'], $response['body']['name'], self::getVat($response['body'])], $regime.'le nom seul');

		});

	}

	/**
	 * La TVA d'une ligne dépend de son compte et de rien d'autre dans la ligne : avec un autre compte, elle se refuse
	 * comme une valeur neuve, et null l'efface. Avec le même compte, tout le reste peut changer.
	 */
	public function testTheVatOfALineFollowsItsAccount(): void {

		$this->eachWithoutVat(function(string $accountingMode, string $regime) {

			$read = $this->createBeforeWithoutVat($accountingMode, $regime);

			foreach([self::ACCOUNT_OTHER, self::ACCOUNT_EXEMPT] as $accountNumber) {

				$account = ['accountNumber' => $accountNumber, 'accountLabel' => \account\AccountLabelLib::pad($accountNumber)];
				$label = $regime.'la première ligne passe au compte '.$accountNumber;

				$lines = $read['lines'];
				$lines[0] = $account + $lines[0];

				$this->assertUnavailable([['vatRate', 1], ['vatCoefficient', 1], ['vatRule', 1]], $this->put($read, $lines), $label.' avec sa TVA');
				$this->assertRead($read, $label.', la trame reste telle quelle');

			}

			$lines[0] = self::WITHOUT_VAT + $lines[0];

			$response = $this->put($read, $lines);

			$this->assertEquals([200, [self::WITHOUT_VAT, self::VAT]], [$response['status'], self::getVat($response['body'])], $regime.'avec null, la TVA de la première ligne est effacée, celle de la seconde reste');

			// Le même compte, et tout le reste de la ligne
			$read = $this->createBeforeWithoutVat($accountingMode, $regime);

			$lines = array_reverse($read['lines']);
			$lines[0] = ['accountLabel' => self::ACCOUNT_OTHER.'0009', 'description' => NULL, 'type' => PatternLine::CREDIT, 'amountMode' => PatternLine::FIXED_AMOUNT, 'amountFixed' => 12.5] + $lines[0];
			$lines[1] = ['type' => PatternLine::CREDIT, 'amountMode' => PatternLine::REMAINING, 'amountValue' => NULL] + $lines[1];

			$response = $this->put($read, $lines);

			$this->assertEquals([200, [self::VAT, self::VAT]], [$response['status'], self::getVat($response['body'] ?? ['lines' => []])], $regime.'le rang, le numéro, le libellé, le sens et la part changent : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

			// Le rang relu est celui de la liste envoyée
			$sent = array_map(fn(array $line, int $position) => array_replace($read['lines'][0], $line, ['position' => $position]), $lines, array_keys($lines));

			$this->assertEquals($sent, $response['body']['lines'], $regime.'et chaque valeur envoyée se relit');

		});

	}

	/**
	 * L'écran ne montre pas ces trois champs sans TVA et construit la trame sans origine : même postés, ils ne se refusent
	 * pas, une ligne gardée conserve sa TVA et une ligne neuve n'en a pas.
	 */
	public function testTheScreenIsNotJudged(): void {

		$this->eachWithoutVat(function(string $accountingMode, string $regime) {

			$read = $this->createBeforeWithoutVat($accountingMode, $regime);

			$getInput = function(array $lines): array {

				$input = ['name' => 'TEST écran', 'thirdParty' => [], 'lineId' => array_map(fn(array $line) => $line['id'] ?? 0, $lines)];

				foreach(array_keys($this->getLine()) as $property) {
					$input[$property] = array_map(fn(array $line) => $line[$property] ?? '', $lines);
				}

				return $input;

			};

			$getBuilt = fn(Pattern $ePattern): array => array_map(
				fn(PatternLine $ePatternLine) => $ePatternLine->extracts(array_keys(self::WITHOUT_VAT)),
				array_values(iterator_to_array($ePattern['cPatternLineBuilt']))
			);

			$new = $this->getLine(self::VAT + ['amountMode' => PatternLine::PERCENTAGE, 'amountValue' => 20.0]);
			$lines = [['vatRate' => 5.5, 'vatRule' => 'inconnu', 'amountValue' => 20.0] + $read['lines'][0], $read['lines'][1], $new];
			$input = $getInput($lines);

			foreach(['les trois champs postés' => $input, 'les trois champs absents, comme l\'écran' => array_diff_key($input, self::WITHOUT_VAT)] as $case => $posted) {

				$ePattern = PatternLib::getById($read['id']);
				$fw = new \FailWatch();

				$ePattern->build(['name', 'linesList'], $posted, new \PropertyList('update'));

				$this->assertTrue($fw->ok(), $regime.$case.', la modification passe : '.json_encode($fw->get()));
				$this->assertEquals([self::VAT, self::VAT, self::WITHOUT_VAT], $getBuilt($ePattern), $regime.$case.', les lignes gardées ont leur TVA et la ligne neuve n\'en a pas');

				$ePattern = new Pattern();
				$fw = new \FailWatch();

				$ePattern->build(['name', 'linesList'], ['lineId' => [0, 0, 0]] + $posted, new \PropertyList('create'));

				$this->assertTrue($fw->ok(), $regime.$case.', la création passe : '.json_encode($fw->get()));
				$this->assertEquals([self::WITHOUT_VAT, self::WITHOUT_VAT, self::WITHOUT_VAT], $getBuilt($ePattern), $regime.$case.', aucune ligne neuve n\'a de TVA');

			}

		});

	}

	/** Deux tiers de la structure, par ordre de nom, qui est celui où la trame les rend. */
	private function createThirdPartyIds(): array {

		return array_map(function(string $name): int {

			$eThirdParty = new \thirdParty\ThirdParty(['name' => $name.' '.uniqid()]);
			\thirdParty\ThirdPartyLib::create($eThirdParty); // Sans build() : seul le nom, unique, serait jugé

			return $eThirdParty['id'];

		}, ['TEST tiers A', 'TEST tiers B']);

	}

	private function putThirdParties(array $read, mixed $thirdPartiesList): array {
		return $this->callApi('PUT', 'pattern/{id}', ['properties' => ['thirdPartiesList'], 'thirdPartiesList' => $thirdPartiesList], ['id' => $read['id']]);
	}

	private function assertRefused(string $code, array $response, string $label): void {
		$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
	}

	/** Ce qui n'est pas une liste d'identifiants se refuse, et la trame garde ses tiers. */
	public function testEachRegimeThirdPartiesAreNamedByTheirId(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			[$id, $idOther] = $this->createThirdPartyIds();

			$read = $this->create([$this->getLine()], $regime.'la trame');
			$response = $this->putThirdParties($read, [(string)$id, $idOther]);

			$this->assertEquals([200, [$id, $idOther]], [$response['status'], $response['body']['thirdParties'] ?? NULL], $regime.'un identifiant en texte, l\'autre en nombre');

			$read = $response['body'];

			foreach([
				'true' => TRUE,
				'false' => FALSE,
				'un texte' => 'abc',
				'un texte vide' => '',
				'un identifiant hors d\'une liste' => $id,
				'une liste de listes' => [[$id]],
				'[true]' => [TRUE],
				'[null]' => [NULL],
				'un identifiant suivi de lettres' => [$id.'abc'],
				'un nombre à virgule, que PHP tronque en l\'identifiant du tiers' => [$id + 0.5],
				'un tiers nommé et true' => [$id, TRUE],
			] as $label => $value) {

				$this->assertRefused('Pattern::thirdPartiesList.ids', $this->putThirdParties($read, $value), $regime.'modification, '.$label);
				$this->assertRead($read, $regime.$label.', la trame garde ses deux tiers');

				$patterns = Pattern::model()->count();

				$response = $this->callApi('POST', 'pattern', ['thirdPartiesList' => $value] + $this->getBody([$this->getLine()]));

				$this->assertRefused('Pattern::thirdPartiesList.ids', $response, $regime.'création, '.$label);
				$this->assertEquals($patterns, Pattern::model()->count(), $regime.$label.', aucune trame créée');

			}

			foreach(['[]' => [], 'null' => NULL] as $label => $empty) {

				$response = $this->putThirdParties($read, [$id, $idOther]);

				$this->assertEquals([200, [$id, $idOther]], [$response['status'], $response['body']['thirdParties'] ?? NULL], $regime.'la trame a deux tiers');

				$response = $this->putThirdParties($read, $empty);

				$this->assertEquals([200, []], [$response['status'], $response['body']['thirdParties'] ?? NULL], $regime.$label.' retire tous les tiers');

			}

		});

	}

	/** Une ligne se modifie sous son identifiant et rien d'approchant. Sans identifiant, elle est neuve. */
	public function testEachRegimeLinesAreNamedByTheirId(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			$read = $this->create($this->getLines([], []), $regime.'la trame');
			$ids = array_column($read['lines'], 'id');

			$getLines = fn(array $id): array => [$id + ['description' => 'Réécrite'] + array_diff_key($read['lines'][0], ['id' => TRUE]), $read['lines'][1]];

			foreach([
				'l\'identifiant suivi de lettres' => $ids[0].'abc',
				'un nombre à virgule, que PHP tronque en l\'identifiant de la ligne' => $ids[0] + 0.5,
				'un nombre négatif' => - $ids[0],
				'un texte' => 'abc',
				'true' => TRUE,
				'false' => FALSE,
				'une liste' => [$ids[0]],
			] as $label => $value) {

				$this->assertRefused('Pattern::linesList.ids', $this->put($read, $getLines(['id' => $value])), $regime.'modification, '.$label);
				$this->assertRead($read, $regime.$label.', la trame garde ses deux lignes');

				$patterns = Pattern::model()->count();

				$this->assertRefused('Pattern::linesList.ids', $this->post([['id' => $value] + $this->getLine()]), $regime.'création, '.$label);
				$this->assertEquals($patterns, Pattern::model()->count(), $regime.$label.', aucune trame créée');

			}

			$response = $this->put($read, $getLines(['id' => (string)$ids[0]]));

			$this->assertEquals(
				[200, $ids, 'Réécrite'],
				[$response['status'], array_column($response['body']['lines'] ?? [], 'id'), $response['body']['lines'][0]['description'] ?? NULL],
				$regime.'l\'identifiant en texte modifie la ligne'
			);

			foreach(['aucun identifiant' => [], 'null' => ['id' => NULL]] as $label => $id) {

				$response = $this->put($read, $getLines($id));
				$idsNew = array_column($response['body']['lines'] ?? [], 'id');

				$this->assertEquals([200, 2, $ids[1]], [$response['status'], count($idsNew), $idsNew[1] ?? NULL], $regime.$label.', la seconde ligne reste');
				$this->assertTrue(in_array($idsNew[0], $ids) === FALSE, $regime.$label.', la première ligne est neuve');

			}

		});

	}

	/** Deux lignes, avec de la TVA dans une structure qui en a, l'exercice étant tenu comme le cas l'annonce. */
	private function createInRegime(string $accountingMode, bool $hasVat, string $label): array {

		$this->setRegime($accountingMode, $hasVat);

		$vat = $hasVat ? self::VAT : self::WITHOUT_VAT;
		$read = $this->create($this->getLines($vat, $vat), $label.'la trame');

		$this->assertEquals([$vat, $vat], self::getVat($read), $label.'ses lignes ont la TVA de la structure');
		$this->assertEquals([$accountingMode], array_values(array_unique(\financialYear\FinancialYear::model()->select('accountingMode')->getCollection()->getColumn('accountingMode'))), $label.'l\'exercice est tenu ainsi');

		return $read;

	}

	/** Un seul refus, dont le message nomme l'entrée fautive. */
	private function assertLineRefused(string $code, string $name, array $response, string $label): void {

		$this->assertRefused($code, $response, $label);

		$message = $response['body'][0]['message'] ?? '';

		$this->assertTrue(str_contains(' '.$message.' ', ' '.$name.' '), $label.', le message nomme '.$name.' : « '.$message.' »');

	}

	/**
	 * Une trame perdait la ligne envoyée par son seul numéro, derrière un 200, et une ligne dont une clé était mal écrite
	 * s'enregistrait sans elle, derrière un 201 (relevé le 2026-12-25).
	 */
	public function testEachRegimeAnUnreadableLineRefusesTheList(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			$read = $this->createInRegime($accountingMode, $hasVat, $regime);
			$ids = array_column($read['lines'], 'id');

			// Seule, cette ligne couvre le montant : la trame resterait juste sans l'autre
			$full = ['amountMode' => PatternLine::FULL, 'amountValue' => NULL] + $read['lines'][0];
			$rest = $read['lines'][1];

			foreach([
				'le seul numéro de la ligne' => [[$full, $ids[1]], 'Pattern::linesList.object', 'linesList[1]'],
				'un texte' => [['x', $full], 'Pattern::linesList.object', 'linesList[0]'],
				'null' => [[$full, NULL], 'Pattern::linesList.object', 'linesList[1]'],
				'une ligne hors d\'une liste' => [$full, 'Pattern::linesList.object', 'linesList[amountMode]'],
				'un texte sous une clé en HTML' => [['<b>a</b>' => 'x'], 'Pattern::linesList.object', 'linesList[<b>a</b>]'],
				'description mal écrite' => [[array_diff_key($full, ['description' => TRUE]) + ['descripton' => 'Frais']], 'property_unknown', 'linesList[0].descripton'],
				'une clé de trop, après une ligne juste' => [[$read['lines'][0], $rest + ['montant' => 12]], 'property_unknown', 'linesList[1].montant'],
				'ID au lieu de id' => [[$read['lines'][0], ['ID' => $ids[1]] + array_diff_key($rest, ['id' => TRUE])], 'property_unknown', 'linesList[1].ID'],
			] as $label => [$lines, $code, $name]) {

				$this->assertLineRefused($code, $name, $this->put($read, $lines), $regime.'modification, '.$label);
				$this->assertLineRefused($code, $name, $this->callApi('PUT', 'pattern/{id}', ['properties' => ['linesList'], 'linesList' => $lines], ['id' => $read['id']]), $regime.'modification des seules lignes, '.$label);
				$this->assertRead($read, $regime.$label.', la trame garde ses deux lignes');

				$patterns = Pattern::model()->count();

				$this->assertLineRefused($code, $name, $this->post($lines), $regime.'création, '.$label);
				$this->assertEquals($patterns, Pattern::model()->count(), $regime.$label.', aucune trame créée');

			}

			$response = $this->put($read, [$full]);

			$this->assertEquals([200, [$ids[0]]], [$response['status'], array_column($response['body']['lines'] ?? [], 'id')], $regime.'une ligne absente de la liste est supprimée');

		});

	}

	/** L'identifiant d'une ligne que la trame ne porte pas en créait une neuve, celle que le client visait étant supprimée. */
	public function testEachRegimeALineThePatternDoesNotHoldIsRefused(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			$read = $this->createInRegime($accountingMode, $hasVat, $regime);
			$readOther = $this->createInRegime($accountingMode, $hasVat, $regime.'une autre trame, ');

			[$first, $second] = $read['lines'];

			foreach([
				'la ligne d\'une autre trame' => [[$first, ['id' => $readOther['lines'][1]['id']] + $second], 'Pattern::linesList.unknown', 'linesList[1].id'],
				'un identifiant que rien ne porte' => [[['id' => 4000000000] + $first, $second], 'Pattern::linesList.unknown', 'linesList[0].id'],
				'0' => [[['id' => 0] + $first, $second], 'Pattern::linesList.unknown', 'linesList[0].id'],
				'la même ligne deux fois' => [[$first, ['id' => $first['id']] + $second], 'Pattern::linesList.repeated', 'linesList[1].id'],
				'la même ligne deux fois, une fois en texte' => [[$first, ['id' => (string)$first['id']] + $second], 'Pattern::linesList.repeated', 'linesList[1].id'],
			] as $label => [$lines, $code, $name]) {

				$this->assertLineRefused($code, $name, $this->put($read, $lines), $regime.$label);
				$this->assertRead($read, $regime.$label.', la trame garde ses deux lignes');
				$this->assertRead($readOther, $regime.$label.', et l\'autre trame les siennes');

			}

			$patterns = Pattern::model()->count();

			$this->assertLineRefused('Pattern::linesList.unknown', 'linesList[0].id', $this->post($read['lines']), $regime.'une création avec les lignes lues d\'une autre trame');
			$this->assertEquals($patterns, Pattern::model()->count(), $regime.'aucune trame créée');

			$copied = $this->create(array_map(fn(array $line): array => ['id' => NULL] + $line, $read['lines']), $regime.'les mêmes lignes, leur identifiant à null');

			$this->assertEquals(self::getVat($read), self::getVat($copied), $regime.'la copie a les mêmes lignes');
			$this->assertEquals([], array_intersect(array_column($copied['lines'], 'id'), array_column($read['lines'], 'id')), $regime.'sous leurs propres identifiants');

		});

	}

	/** Une clé écrite par le client revient dans le refus : seul son début en sort. */
	public function testAnUnreadableLineIsExcerpted(): void {

		$response = $this->post([str_repeat('a', 1000000) => 'x']);

		$size = strlen(\JsonView::formatArray($response['body']));

		$this->assertEquals([400, 'Pattern::linesList.object'], [$response['status'], $response['body'][0]['code'] ?? NULL]);
		$this->assertTrue($size > 0 and $size < 1000, 'la réponse pèse '.$size.' octets');

	}

	/** Chaque liste refusée a sa phrase, dans la même réponse. Sans elle, l'API en rendrait une générale. */
	public function testEachListHasItsRefusal(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$response = $this->callApi('POST', 'pattern', ['thirdPartiesList' => TRUE] + $this->getBody([['id' => TRUE] + $this->getLine()]));

		$messages = array_column($response['body'], 'message', 'code');
		ksort($messages);

		$this->assertEquals([400, [
			'Pattern::linesList.ids' => 'Indiquez dans id l\'identifiant de la ligne à modifier, ou null pour une nouvelle ligne.',
			'Pattern::thirdPartiesList.ids' => 'Envoyez les tiers en liste, chacun par son identifiant.',
		]], [$response['status'], $messages]);

	}

	/**
	 * L'écran passe par les mêmes contrôles : le formulaire que la page rend, posté tel quel, ne change rien. Une écriture
	 * ajoutée y a un identifiant vide, et le champ des tiers vidé n'envoie aucune clé. Un envoi forgé se refuse.
	 */
	public function testTheFormStillWrites(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			$ids = $this->createThirdPartyIds();

			$read = $this->create($this->getLines([], []), $regime.'la trame');
			$read = $this->putThirdParties($read, $ids)['body'];

			$ePattern = PatternLib::getById($read['id']);

			$input = $this->readForm(new PatternUi()->update($ePattern, PatternLib::attachAccounts($ePattern['cPatternLine']), $hasVat));

			$this->assertEquals([array_map(strval(...), $ids), array_map(strval(...), array_column($read['lines'], 'id'))], [$input['thirdParty'] ?? NULL, $input['lineId'] ?? NULL], $regime.'le formulaire porte les tiers et les lignes, en texte');

			$this->assertSubmitted($input, $regime.'le formulaire tel quel');
			$this->assertRead($read, $regime.'le formulaire tel quel ne change rien');

			foreach([
				'Pattern::thirdPartiesList.ids' => ['thirdParty' => [$ids[0].'abc']],
				'Pattern::linesList.ids' => ['lineId' => [$input['lineId'][0].'abc', $input['lineId'][1]]]
			] as $code => $forged) {

				$thrown = $this->submitForm($forged + $input);

				$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has($code), $regime.$code.' : '.$this->describeThrown($thrown));
				$this->assertRead($read, $regime.$code.', la trame ne bouge pas');

			}

			$input['lineId'][1] = '';

			$this->assertSubmitted($input, $regime.'une écriture neuve');

			$idsNew = array_column($this->read($read['id'])['lines'], 'id');

			$this->assertEquals([2, $read['lines'][0]['id']], [count($idsNew), $idsNew[0]], $regime.'la première écriture reste');
			$this->assertTrue($idsNew[1] !== $read['lines'][1]['id'], $regime.'la seconde est neuve');

			unset($input['thirdParty']);
			$input['lineId'] = array_map(strval(...), $idsNew);

			$this->assertSubmitted($input, $regime.'le champ des tiers vidé');

			$this->assertEquals([[], $idsNew], [$this->read($read['id'])['thirdParties'], array_column($this->read($read['id'])['lines'], 'id')], $regime.'les tiers sont retirés, et eux seuls');

		});

	}

	private function submitForm(array $input): \Throwable {
		return $this->replayPage('journal/pattern', 'doUpdate', 'POST', \user\UserLib::getByEmail('decor.f1.comptable@example.org'), ['structure' => (string)$this->eStructure['id']] + $input);
	}

	private function assertSubmitted(array $input, string $label): void {

		$thrown = $this->submitForm($input);

		$this->assertTrue($thrown instanceof \RedirectAction, $label.' s\'enregistre : '.$this->describeThrown($thrown));

	}

	/** Les champs que le navigateur envoie, dans leur forme de `$_POST`. */
	private function readForm(string $html): array {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR);

		$fields = [];

		foreach($document->querySelectorAll('input[name], select[name], textarea[name]') as $node) {

			if(in_array($node->getAttribute('type'), ['checkbox', 'radio'], TRUE) and $node->hasAttribute('checked') === FALSE) {
				continue;
			}

			$value = match($node->localName) {
				'select' => ($node->querySelector('option[selected]') ?? $node->querySelector('option'))?->getAttribute('value') ?? '',
				'textarea' => $node->textContent,
				default => $node->getAttribute('value') ?? ''
			};

			$fields[] = urlencode($node->getAttribute('name')).'='.urlencode($value);

		}

		parse_str(implode('&', $fields), $input);

		return $input;

	}

	/** Le corps que les exemples de la référence composent, un par champ, pour la création puis pour la modification. */
	public function testEachRegimeTheDocumentedExamplePasses(): void {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		$spec = \dev\ApiDocLib::buildOpenApiSpec([Pattern::class], $libModule);

		$getSchema = function(array $content): string {
			return substr(($content['oneOf'][0] ?? $content)['$ref'], strlen('#/components/schemas/'));
		};

		$getExample = function(array $schema) use(&$getExample): mixed {

			if(array_key_exists('example', $schema)) {
				return $schema['example'];
			}

			return match($schema['type']) {
				'object' => array_map($getExample, $schema['properties']),
				'array' => [$getExample($schema['items'])],
				default => NULL
			};

		};

		[$create, $update] = array_map(
			fn(array $operation) => $getExample($spec['components']['schemas'][$getSchema($operation['requestBody']['content']['application/json']['schema'])]),
			[$spec['paths']['/pattern']['post'], $spec['paths']['/pattern/{id}']['put']]
		);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($create, $update) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			$response = $this->callApi('POST', 'pattern', $create);

			$this->assertEquals(201, $response['status'], $regime.'l\'exemple de POST pattern : '.json_encode([$create, $response['body']], JSON_UNESCAPED_UNICODE));

			$id = $response['body']['id'];

			$this->assertEquals([self::ACCOUNT_EXEMPT, self::WITHOUT_VAT], [$response['body']['lines'][0]['accountNumber'], self::getVat($response['body'])[0]], $regime.'la ligne de l\'exemple');

			$response = $this->callApi('PUT', 'pattern/{id}', $update, ['id' => $id]);

			$this->assertEquals(200, $response['status'], $regime.'l\'exemple de PUT pattern : '.json_encode([$update, $response['body']], JSON_UNESCAPED_UNICODE));

		});

	}

}
?>
