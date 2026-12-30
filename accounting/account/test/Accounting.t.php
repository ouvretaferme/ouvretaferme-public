<?php
namespace account;

/**
 * Base pour les tests d'intégration de la comptabilité.
 *
 * Principe :
 * - on se connecte à la base de la structure de référence, F1 du décor (`FixtureLib::F1`) ; la
 *   compta est multi-tenant, une base physique par structure ;
 * - chaque test tourne dans une transaction annulée en tearDown → rien ne persiste ;
 * - helpers financialYearByYear() / findFinancialYearByYear() pour récupérer un exercice réel.
 *
 * ⚠️ Les données de la structure #7, sur laquelle restent les tests qui déclarent
 * `const STRUCTURE = 7`, ne sont PAS gelées, contrairement à ce que ce commentaire a longtemps
 * affirmé. Les tests, eux, ne polluent rien : leur transaction est annulée. Mais les essais manuels
 * dans le produit écrivent pour de bon, dans le même exercice ouvert, et déplacent tout ce sur quoi
 * un test s'appuierait sans l'avoir posé lui-même.
 *
 * Vu en vrai le 2026-08-22 : BalanceSheetDepreciation exigeait une classe d'immobilisation portant
 * plus de 500 € de brut sur l'exercice ouvert. Il y en avait une, à 512 €. Une cession d'essai de
 * 750 € a fait passer la classe à -238 €, le test a levé une exception, et une exception interrompt le
 * fichier ET tous les suivants : 201 assertions ont disparu derrière un « 0 failed » rassurant.
 *
 * Un test pose donc l'état sur lequel il porte, il ne le cherche pas. Ce qui se lit sans être posé se
 * limite au décor : l'existence de la structure, d'un exercice, d'un compte au plan.
 *
 * Toutes les écritures compta partagent la même connexion (server = host:port), donc un seul
 * beginTransaction()/rollBack() couvre account + journal.
 *
 * Lancement : dev/test package=<package> file=<Fichier>
 */
abstract class AccountingTest extends \dev\TransactionTest {

	/** Structure de référence : F1 du décor, assujettie, à l'engagement, exercices 2024 et 2025 clos, 2026 ouvert */
	const STRUCTURE = \structure\FixtureLib::F1;

	protected \structure\Structure $eStructure;

	/** Un scénario de playRegime() ou applyRegime() a pu écrire l'assujettissement : tearDown() doit l'oublier */
	private bool $isRegimeApplied = FALSE;

	/** Le scénario en cours : la boucle qui le joue, ce qui le nomme, l'assujettissement qu'il annonce, les assertions vraies d'avant lui */
	private ?array $regimePlayed = NULL;

	/** Un scénario du cas a eu besoin de la ligne de sa boucle dans RegimeLoopSentinel : checkRegimeLoop() la garde */
	private bool $isRegimeUnposed = FALSE;

	/** Les échecs comptés avant le cas */
	private int $koBefore = 0;

	public function init(): void {

		// On se connecte à la base de la structure de référence
		// (static:: pour qu'une sous-classe puisse cibler une autre structure, ex livre des recettes)
		$this->eStructure = \structure\Structure::model()
			->select(['id', 'version', 'type', 'producerType', 'legalCountry', 'legalPostcode'])
			->whereId(static::STRUCTURE)
			->get();

		if($this->eStructure->empty()) {
			throw new \Exception('Structure de référence #'.static::STRUCTURE.' introuvable : sème le décor par structure/configure/fixtureAi write=1, ou importe la copie de production pour une structure réelle');
		}

		\structure\StructureLib::connectDatabase($this->eStructure, migrate: TRUE);

	}

	public function setUp(): void {

		if($this->regimePlayed === NULL) {
			$this->isRegimeUnposed = FALSE;
			$this->koBefore = $this->getKo();
		}

		parent::setUp();

		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		// Les tests choisissent l'assujettissement et l'exigibilité par le réglage du jour, et la lecture
		// à une date fait primer l'historique sur lui (getConfigurationForDate(), getVatChargeabilityByDate())
		$this->deleteHistory(['hasVat', 'vatChargeability']);

	}

	private function deleteHistory(array $fields): void {

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('IN', $fields)
			->delete();

	}

	protected function getTransactionModel(): \ModuleModel {
		return \journal\Operation::model();
	}

	/**
	 * Le rollback défait la base, pas la mémoire. Un test qui crée un exercice puis le relit laisse
	 * dans les mémoïsations du Lib une liste qui contient l'exercice annulé : le test suivant la lit
	 * telle quelle et échoue sans rapport avec son objet. La purge suit donc le rollback.
	 *
	 * Le plan comptable obéit à la même règle : `AccountLib::deferred()` mémoïse les comptes d'un
	 * exercice pour la durée du processus, et seule `emptyCache()` l'invalide. Un test qui retire des
	 * comptes puis fait relire le plan laisse donc un plan amputé à toute la campagne, et la pièce
	 * d'un autre paquet sort ensuite avec une ligne sans compte, que l'import écarte. La purge vide
	 * le mémo entier, avec les comptes utilisés qu'il garde par structure, parce que sa clé porte
	 * aussi la date du Clock : un exercice annulé ou une date déplacée y laisseraient, pour toute la
	 * campagne, un plan que `getAll()` ne retrouve plus.
	 *
	 * Les journaux aussi : l'import à l'engagement crée le journal de banque à son premier règlement,
	 * et le mémo de `JournalCodeLib::deferred()` le garderait avec un id que le rollback a défait.
	 * De même pour les dépréciations que `DepreciationLib` mémorise par exercice : une clôture qui les
	 * lit vides les garderait vides pour le cas suivant qui en pose une.
	 *
	 * Et pour la connexion à la plateforme de facturation électronique, que le connecteur mémorise par
	 * structure : un partenaire posé dans la transaction y resterait après le rollback, et le cas suivant
	 * se croirait connecté. `\invoicing\PlatformLib::forget()` l'oublie pour la seule structure du cas,
	 * et cela suffit : aucun test qui dérive d'ici ne pose de partenaire pour une autre structure, et la
	 * fixture du connecteur qui en pose un vide déjà la mémoire de toutes les structures.
	 *
	 * Et pour l'assujettissement qu'un cas a posé, par applyRegime() ou dans un scénario d'eachRegime() : le produit l'a
	 * mémorisé, et le cas suivant lirait la structure dans le régime du précédent.
	 */
	public function tearDown(): void {

		// Appelé par un scénario, tearDown() défait ce qu'il a posé sans finir le cas
		if($this->regimePlayed === NULL) {
			$this->checkRegimeLoop();
		} else {
			$this->checkRegimePlayed();
		}

		parent::tearDown();

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		\journal\JournalCodeLib::clearCache();
		\asset\ExpenseLib::emptyCache();
		\invoicing\PlatformLib::forget($this->eStructure);
		new \ReflectionProperty(\asset\DepreciationLib::class, 'cDepreciationByFinancialYear')->setValue(NULL, []);

		foreach(['cAccountByKey', 'usedByStructure'] as $property) {
			new \ReflectionProperty(\account\AccountLib::class, $property)->setValue(NULL, []);
		}

		if($this->isRegimeApplied) {
			\structure\ConfigurationLib::forget($this->eStructure);
			$this->isRegimeApplied = FALSE;
		}

	}

	/**
	 * Récupère un exercice réel de la structure de référence par son année de début
	 * (élément vide si introuvable).
	 */
	protected function findFinancialYearByYear(string $year): \financialYear\FinancialYear {

		foreach(\financialYear\FinancialYearLib::getAll() as $eFinancialYear) {
			if(str_starts_with($eFinancialYear['startDate'], $year)) {
				return $eFinancialYear;
			}
		}

		return new \financialYear\FinancialYear();

	}

	/**
	 * Parcourt les quatre régimes comptables et joue le scénario sur chacun.
	 *
	 * Le régime (`financialYear.accountingMode`) et l'assujettissement à la TVA
	 * (`structureConfiguration.hasVat`) sont deux axes indépendants : aucun des quatre cas n'est un
	 * cas particulier des autres, et rien ne se déduit de l'un sur l'autre — le micro-BA se tient
	 * très souvent en comptabilité complète.
	 *
	 * Passer par ce helper plutôt que d'énumérer les cas à la main : une consigne s'oublie, une
	 * boucle non. Deux défauts trouvés en recette le 29/08/2026 portaient sur des branches jamais
	 * exécutées — 120 € qui devenaient 100 sur une structure non assujettie, et dix trames livrées
	 * au livre des recettes dont huit étaient le doublon d'une autre.
	 *
	 * Le scénario reçoit ($accountingMode, $hasVat) et pose lui-même l'état dont il a besoin, le régime par
	 * applyRegime(). Il échoue s'il juge sans que la structure porte l'assujettissement qu'il annonce.
	 */
	protected function eachRegime(\Closure $scenario): void {

		$modes = [
			\financialYear\FinancialYear::ACCOUNTING,
			\financialYear\FinancialYear::CASH_RECEIPTS,
		];

		foreach($modes as $accountingMode) {

			foreach([TRUE, FALSE] as $hasVat) {
				$this->playRegime(__FUNCTION__, $accountingMode, $hasVat, $scenario);
			}

		}

	}

	/**
	 * Pose le régime d'un exercice du décor : la tenue de sa comptabilité et l'assujettissement de la structure à la TVA.
	 *
	 * Le produit lit les réglages d'une structure une fois par processus (`\structure\ConfLib::getByStructure()`). Écrit
	 * sans vider cette mémoire, l'assujettissement reste celui de la première lecture : une non assujettie est jugée
	 * comme une assujettie, et le cas passe sur le mauvais régime.
	 *
	 * L'historique de l'assujettissement prime sur le réglage à une date : il est retiré, et un cas qui en veut un le pose
	 * après cet appel.
	 *
	 * Sans $accountingType, l'engagement en comptabilité, et la trésorerie au livre des recettes, qui n'admet qu'elle.
	 */
	protected function applyRegime(\financialYear\FinancialYear $eFinancialYear, string $accountingMode, bool $hasVat, ?string $accountingType = NULL): void {

		$eFinancialYear->merge([
			'accountingMode' => $accountingMode,
			'accountingType' => $accountingType ?? match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => \financialYear\FinancialYear::ACCRUAL,
				\financialYear\FinancialYear::CASH_RECEIPTS => \financialYear\FinancialYear::CASH,
			},
		]);

		// Sans build() : l'écran de l'exercice refuse de changer la tenue d'un exercice qui porte des écritures, et
		// l'assujettissement se choisit dans la configuration, à une date d'effet que le cas n'éprouve pas
		\financialYear\FinancialYear::model()
			->select('accountingMode', 'accountingType')
			->update($eFinancialYear);

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		$this->deleteHistory(['hasVat']);

		$this->isRegimeApplied = TRUE;

		\structure\ConfigurationLib::forget($this->eStructure);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/**
	 * Joue le scénario en comptabilité puis au livre des recettes, sans parcourir l'assujettissement à la TVA : quand le
	 * produit ne le lit pas sur le chemin éprouvé, les quatre passages d'eachRegime() en jouent deux en double.
	 *
	 * Le scénario pendant lequel l'assujettissement est lu échoue, le message nommant la ligne qui l'a lu, et se joue alors
	 * par eachRegime(). La lecture compte pour n'importe quelle structure, par conf(), par readByStructure(), par le modèle
	 * ou à une date, même après un forget(). Créer une vente en fait une, sauf si le cas lui donne `hasVat` : sans lui, ce
	 * décor se pose avant l'appel.
	 *
	 * Ne sont pas vus : la valeur déduite avant le scénario et portée par un élément qu'il reçoit, comme
	 * `$eFinancialYear['hasVat']` ; la ressource d'API des réglages, qui lit par un modèle à elle ; la colonne que la base
	 * filtre ou calcule, qu'un `isset()` teste, ou que recopie un parcours de l'élément entier, comme un `foreach`, un
	 * `merge()`, un `getArrayCopy()`, un `(array)` ou un `json_encode()` ; l'historique lu sans le réglage, celui que le
	 * scénario écrit puis retire, et celui d'une autre structure que celle du test ; ce qui précède ou suit un appel
	 * d'eachAccountingMode() dans le scénario ; un second processus.
	 *
	 * Le scénario reçoit ($accountingMode) et pose lui-même l'état dont il a besoin.
	 */
	protected function eachAccountingMode(\Closure $scenario): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$readers = $this->getHasVatReaders(fn() => $scenario($accountingMode));

			if($readers !== []) {
				$this->assertEquals([], $readers, $accountingMode.' : le scénario lit l\'assujettissement à la TVA, il se joue donc par eachRegime(). Lu par '.implode(', ', $readers));
			}

		}

	}

	/**
	 * Les lignes qui lisent l'assujettissement d'une structure pendant le scénario. Le modèle y rend des réglages qui notent
	 * leur lecteur, et l'historique, qui répondrait à leur place à une date, est retiré.
	 */
	private function getHasVatReaders(\Closure $scenario): array {

		$eConfigurationRead = new class extends \structure\Configuration {

			public static array $readers = [];

			public function getModule(): string {
				return \structure\Configuration::class;
			}

			public function offsetGet(mixed $key): mixed {

				if($key === 'hasVat') {
					self::$readers[] = self::getReader();
				}

				return parent::offsetGet($key);

			}

			/** La première ligne hors du cadriciel et de ce qui sert les réglages dans `base/structure`. */
			private static function getReader(): string {

				$places = array_map(
					fn(array $frame) => substr($frame['file'] ?? '', strlen(LIME_DIRECTORY) + 1).':'.($frame['line'] ?? ''),
					array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 1)
				);

				return array_find($places, fn(string $place) => preg_match('#^(|(framework|base/structure/(lib|module))/.*):#', $place) === 0) ?? $places[0];

			}

		};

		$eConfigurationRead::$readers = [];

		$mConfiguration = \structure\Configuration::model();
		$module = new \ReflectionProperty(\ModuleModel::class, 'module');

		$this->deleteHistory(['hasVat']);
		\structure\ConfigurationLib::forgetAll();

		$module->setValue($mConfiguration, $eConfigurationRead::class);

		try {
			$scenario();
		} finally {
			$module->setValue($mConfiguration, \structure\Configuration::class);
			\structure\ConfigurationLib::forgetAll();
		}

		// Les lectures à une date qui suivent son écriture n'ont pas été vues
		$hasHistory = \structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->exists();

		if($hasHistory) {
			$eConfigurationRead::$readers[] = 'structure\ConfigurationHistory, écrit pendant le scénario';
		}

		return array_values(array_unique($eConfigurationRead::$readers));

	}

	/**
	 * Le passage d'un exercice à l'engagement au livre des recettes l'année suivante, depuis les deux régimes
	 * d'imposition qui le permettent, assujettie ou non : le micro-BA, où l'année d'avant compte déjà les sommes
	 * encaissées, et le réel, dont la créance se retire de la première année au micro-BA (article 64 bis du CGI). Le
	 * second exercice est toujours au micro-BA, tenu au livre.
	 *
	 * Comme eachRegime(), le scénario pose lui-même l'état dont il a besoin. Il reçoit ($taxSystemBefore, $hasVat).
	 */
	protected function eachSwitch(\Closure $scenario): void {

		foreach([\financialYear\FinancialYear::MICRO_BA, \financialYear\FinancialYear::BA_REEL_SIMPLIFIE] as $taxSystemBefore) {

			foreach([TRUE, FALSE] as $hasVat) {
				$this->playRegime(__FUNCTION__, $taxSystemBefore, $hasVat, $scenario);
			}

		}

	}

	/**
	 * Joue un scénario en vidant d'abord ce que le produit a mémorisé des réglages de la structure : un scénario qui écrit
	 * l'assujettissement sans applyRegime() est lu dans celui qu'il écrit, et non dans celui du scénario d'avant.
	 *
	 * Vider avant chaque scénario cache aussi, d'un scénario à l'autre, le produit qui écrirait ce réglage sans l'oublier :
	 * ConfForgetSentinel le voit.
	 *
	 * @param string $loop La méthode qui parcourt
	 * @param string $mode Ce que le passage pose en plus de l'assujettissement
	 */
	private function playRegime(string $loop, string $mode, bool $hasVat, \Closure $scenario): void {

		$this->isRegimeApplied = TRUE;

		\structure\ConfigurationLib::forget($this->eStructure);

		$rScenario = new \ReflectionFunction($scenario);

		// Un scénario peut parcourir une autre boucle : la sienne finie, il se juge encore sous ce qu'il annonce
		$regimePlayedBefore = $this->regimePlayed;
		$this->regimePlayed = [
			'loop' => $loop,
			'label' => $loop.'() de '.basename($rScenario->getFileName()).':'.$rScenario->getStartLine().', '.$mode,
			'hasVat' => $hasVat,
			'ok' => $this->getOk(),
		];

		try {
			$scenario($mode, $hasVat);
			$this->checkRegimePlayed();
		} finally {
			$this->regimePlayed = $regimePlayedBefore;
		}

	}

	/**
	 * Ce que porte la structure quand le scénario finit, ou quand il rend son décor par tearDown() pour en rejouer un
	 * autre : la base ne porte plus ensuite ce sur quoi il a jugé.
	 *
	 * Deux scénarios échouent. Celui qui finit sur une lecture faite avant son écriture : la mémoire ne sert alors ni
	 * l'assujettissement qu'il annonce, ni celui de la base. Et celui qui a affirmé quelque chose sans que la structure
	 * porte l'assujettissement annoncé, en base, en mémoire ou à une date de l'historique : le plus souvent, il rejoue
	 * l'autre cas sous une étiquette fausse. Échoue aussi celui qui juge juste, mais donne la valeur au produit sans que la
	 * structure la porte, ou la change avant de finir ; et celui qui contrôle son décor avant de se rendre, ce contrôle
	 * étant une affirmation. Un scénario qui n'a rien affirmé de vrai n'a rien annoncé : il s'est rendu sur un croisement
	 * impossible, ou son décor manquait.
	 *
	 * Ne sont pas vus : l'assujettissement posé après ce que le scénario affirme ; ce qui s'affirme après la boucle, sur ce
	 * qu'un scénario muet a relevé ; une affirmation que l'assujettissement ne fait pas varier ; la lecture faite trop tôt,
	 * quand la mémoire a été vidée depuis ; l'historique qui dirait le contraire du réglage annoncé, ou qui porte les deux
	 * valeurs à deux dates et sert ainsi les deux étiquettes ; le scénario qu'une exception arrête, quand le cas l'attrape ;
	 * une autre structure que celle du test ; la tenue de l'exercice, que FinancialYearLib garde à part.
	 */
	private function checkRegimePlayed(): void {

		['loop' => $loop, 'label' => $label, 'hasVat' => $hasVat, 'ok' => $okBefore] = $this->regimePlayed;

		$this->regimePlayed['ok'] = $this->getOk();

		$isMemorized = \structure\ConfigurationLib::isMemorized($this->eStructure);

		if($isMemorized and $this->eStructure->conf()['hasVat'] === $hasVat) {
			return;
		}

		$hasVatWritten = \structure\ConfigurationLib::readByStructure($this->eStructure)['hasVat'];
		$hasVatRead = $isMemorized ? $this->eStructure->conf()['hasVat'] : $hasVatWritten;

		$label .= ', scénario annoncé '.($hasVat ? 'assujetti' : 'non assujetti').' à la TVA : la base porte hasVat = '.json_encode($hasVatWritten);

		if($hasVatRead !== $hasVatWritten) {
			$this->assertEquals($hasVatWritten, $hasVatRead, $label.', le produit lit encore '.json_encode($hasVatRead).', gardé en mémoire d\'une lecture faite avant l\'écriture. Écrit par le scénario, il se pose par applyRegime(), qui vide cette mémoire ; écrit par le produit, c\'est au produit de l\'oublier');
			return;
		}

		if(
			$hasVatWritten === $hasVat or
			$this->getOk() === $okBefore or
			\structure\ConfigurationHistoryLib::getByField($this->eStructure, 'hasVat')->contains(fn(\structure\ConfigurationHistory $e) => $e['value']['hasVat'] === $hasVat)
		) {
			return;
		}

		$this->isRegimeUnposed = TRUE;

		if($this->isRegimeLoopDeclared()) {
			return;
		}

		$this->assertEquals($hasVat, $hasVatWritten, $label.', alors que le scénario a affirmé quelque chose. Il pose l\'assujettissement annoncé par applyRegime() avant ce qu\'il juge, et le garde jusqu\'à sa fin ; si la demande dit que l\'assujettissement ne change rien au résultat, '.match($loop) {
			'eachRegime' => 'la boucle passe par eachAccountingMode(), qui ne parcourt que les deux tenues',
			'eachSwitch' => 'la boucle ne parcourt que les deux régimes d\'imposition',
		});

	}

	/**
	 * Une boucle déclarée dans RegimeLoopSentinel rend sa ligne quand le cas finit sans qu'aucun scénario n'en ait eu
	 * besoin : elle pose désormais ce qu'elle annonce, ou ne parcourt plus l'assujettissement. Un cas qui a échoué s'est
	 * peut-être arrêté avant elle.
	 */
	private function checkRegimeLoop(): void {

		if($this->isRegimeUnposed or $this->getKo() > $this->koBefore or $this->isRegimeLoopDeclared() === FALSE) {
			return;
		}

		$this->assertFail('la boucle de '.$this->getTestMethod().'() n\'annonce plus d\'assujettissement à la TVA sans que la structure le porte : retirer sa ligne de RegimeLoopSentinelTest::DECLARED (accounting/account/test/RegimeLoopSentinel.t.php)');

	}

	private function isRegimeLoopDeclared(): bool {

		$file = substr(new \ReflectionClass(static::class)->getFileName(), strlen(\dev\SentinelLib::getRoot()) + 1);

		return isset(RegimeLoopSentinelTest::DECLARED[$file.':'.$this->getTestMethod()]);

	}

	/**
	 * Un refus d'invariant levé par le Lib en \NotExpectedAction, dans la transaction que le Lib a ouverte.
	 *
	 * Une page attrape l'action (Page.php) et c'est la fin de la requête, en fermant la connexion, qui annule cette
	 * transaction. Le test redescend la pile à l'étage où il l'a trouvée, sans rien valider : commit() ne s'adresse à
	 * la base qu'au dernier étage, qui reste celui du test, et toutes les écritures compta partagent sa connexion.
	 *
	 * Ce que le Lib a écrit avant de lever reste donc dans la transaction du test : le helper ne sert qu'à un refus
	 * qui lève avant toute écriture.
	 */
	protected function assertWriteRefused(\Closure $write, string $message): void {

		$stack = self::getStack();

		try {
			$write();
			$this->assertTrue(FALSE, $message);
		} catch(\NotExpectedAction) {

			for($level = self::getStack(); $level > $stack; $level--) {
				\journal\Operation::model()->commit();
			}

		}

	}

	private static function getStack(): int {
		return array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));
	}

	/**
	 * Idem, mais lève une exception si l'exercice n'existe pas (pour les cas requis).
	 */
	protected function financialYearByYear(string $year): \financialYear\FinancialYear {

		$eFinancialYear = $this->findFinancialYearByYear($year);

		if($eFinancialYear->empty()) {
			throw new \Exception('Exercice '.$year.' introuvable sur la structure de référence #'.static::STRUCTURE);
		}

		return $eFinancialYear;

	}

}
?>
