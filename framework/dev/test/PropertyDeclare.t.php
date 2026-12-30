<?php
namespace dev;

/**
 * Lot L2 de la refonte en Property builder : la déclaration statique d'un pipeline par
 * `static function properties(\PropertyList $l)` et le builder `$l->property('x')->…`.
 *
 * Les sondes héritent d'un vrai élément, `structure\Community`, qui ne surcharge pas build() : la
 * propriété `quotationMinimum` est bornée `int8(5, 50)` par le .yml, ce qui permet de voir si le
 * contrôle du schéma tourne encore (une valeur hors bornes refusée) ou a été remplacé.
 *
 * Aucun de ces tests ne touche la base : build() ne fait que valider et poser la valeur sur l'élément.
 */

class ProbeDeclareAddAfterCheck extends \structure\Community {

	public static int $declaredTimes = 0;

	public static function properties(\PropertyList $l): void {

		self::$declaredTimes++;

		$l->property('quotationMinimum')
			->addAfterCheck('even', function(int $value): bool {
				return $value % 2 === 0;
			});

	}

}

class ProbeDeclareReplaceCheck extends \structure\Community {

	public static function properties(\PropertyList $l): void {

		$l->property('quotationMinimum')
			->replaceCheck(fn($value): bool => TRUE);

	}

}

class ProbeDeclareThis extends \structure\Community {

	public static function properties(\PropertyList $l): void {

		// Déclarée dans un static, cette closure n'a pas de $this : build() doit le lui donner.
		$l->property('quotationMinimum')
			->addAfterCheck('atLeastSections', function(int $value): bool {
				return $value >= $this['sections'];
			});

	}

}

class ProbeDeclareArgument extends \structure\Community {

	public static int $argumentCalls = 0;

	public static function properties(\PropertyList $l): void {

		$l->property('quotationMinimum')
			->replaceArgument(function(string $property): string {
				self::$argumentCalls++;
				return 'minimum';
			});

	}

}

class ProbeDeclareSkip extends \dev\ErrorTrace {

	public static function properties(\PropertyList $l): void {

		$l->property('line')
			->addAfterCheck('file', function(int $value, \PropertyList $l): bool {
				$l->skipIfNotBuilt('file');
				return TRUE;
			});

	}

}

class ProbeDeclareRequired extends \structure\Community {

	public static function properties(\PropertyList $l): void {

		// sections est retenue parce que son cast ramène un champ absent à 0, ce qu'une étape posée après
		// lui ne distinguerait pas d'une saisie ; testRequiredJudgesTheRawInput le vérifie avant de s'y fier
		$l->property('quotationRegion')->required();
		$l->property('sections')->required(fn(\PropertyList $l): bool => $l->for === 'create');
		$l->property('learningVat')->required(fn(\PropertyList $l): bool => $this->exists() === FALSE);

	}

}

class ProbeDeclareStatic extends \structure\Community {

	public static function properties(\PropertyList $l): void {

		$l->property('quotationMinimum')
			->required(static fn(\PropertyList $l): bool => $l->for === 'create')
			->addAfterCheck('even', static fn(?int $value): bool => $value % 2 === 0);

	}

}

class ProbeDeclareOwnObject extends \structure\Community {

	public static function properties(\PropertyList $l): void {

		$l->property('quotationMinimum')
			->addAfterCheck('multiple', new ProbeMultiple(5)->getStep());

	}

}

class ProbeMultiple {

	public function __construct(private int $divisor) {}

	public function getStep(): \Closure {
		return fn(?int $value): bool => $value % $this->divisor === 0;
	}

}

class ProbeDeclareOwnClass extends \dev\ErrorTrace {

	public static function properties(\PropertyList $l): void {

		$l->property('line')
			->addAfterCheck('limit', ProbeLimit::getStep());

	}

}

class ProbeLimit {

	private const LIMIT = 10;

	public static function getStep(): \Closure {
		return fn(?int $value): bool => $value <= self::LIMIT;
	}

}

class ProbeDeclareReplaced extends \structure\Community {

	public static function properties(\PropertyList $l): void {

		// Chaque étape remplace la valeur comme un module le fait : une valeur déduite, un texte réécrit, des valeurs
		// retirées sur place. `learningVat`, `quotationMargin` et `quotationTrimLow` sont déduites ailleurs.
		$l->property('quotationMinimum')
			->addAfterCast('replace', function(?int &$value): bool {
				$value = 10;
				return TRUE;
			})
			->refuseReplaced();

		$l->property('sections')
			->addAfterCast('replace', function(int &$value): bool {
				$value = 4;
				return TRUE;
			})
			->refuseReplaced();

		$l->property('quotationTrimHigh')
			->replaceArgument(fn(string $property): string => 'trim')
			->addAfterCast('replace', function(int &$value): bool {
				$value = 10;
				return TRUE;
			})
			->refuseReplaced();

		$l->property('quotationRatioHigh')
			->addAfterCast('replace', function(?float &$value): bool {
				$value = 2.5;
				return TRUE;
			})
			->refuseReplaced();

		$l->property('quotationRegion')
			->addAfterCast('replace', function(?string &$value): bool {
				$value = 'BRETAGNE';
				return TRUE;
			})
			->refuseReplaced();

		$l->property('structure')
			->addAfterCast('replace', function(\Element &$eStructure): bool {
				$eStructure = self::getStructure(5);
				return TRUE;
			})
			->refuseReplaced();

		$l->property('shareProduction')
			->addAfterCast('member', function(\Set $share): bool {
				$share->value(self::STAFF, FALSE);
				return TRUE;
			})
			->refuseReplaced();

		$l->property('learningVat')
			->refuseReplaced(fn(?int $vat, \PropertyList $l): ?int => ($l->for === 'create') ? 1 : $this['sections']);

		// Par une méthode et par une closure statiques, qui n'ont pas de $this à recevoir
		$l->property('quotationMargin')
			->refuseReplaced(self::derive(...));

		$l->property('quotationTrimLow')
			->refuseReplaced(static fn(?int $value, \PropertyList $l): int => 5);

		// Un objet que son étape complète ou réduit, une liste d'identifiants qu'elle filtre : hors colonne, comme ce qu'un
		// module range dans une colonne json
		$l->property('dose')
			->addAfterCast('complete', function(?array &$dose): bool {
				$dose = ['value' => (float)$dose['value'], 'unit' => $dose['unit'] ?? 'kg', 'water' => NULL];
				return TRUE;
			})
			->refuseReplaced();

		$l->property('doseKnown')
			->addAfterCast('known', function(?array &$dose): bool {
				$dose = array_intersect_key($dose, ['value' => TRUE, 'unit' => TRUE]);
				return TRUE;
			})
			->refuseReplaced();

		$l->property('references')
			->addAfterCast('known', function(?array &$references): bool {
				$references = array_values(array_intersect([6, 5], $references));
				return TRUE;
			})
			->refuseReplaced();

	}

	public static function derive(?int $value, \PropertyList $l): int {
		return 5;
	}

	// La seule référence que porte cet élément
	public static function getStructure(int $id): \Element {
		return new \structure\Structure(['id' => $id]);
	}

}

class PropertyDeclareTest extends \Test {

	private function accepts(\Element $e, int $value, string $key = 'quotationMinimum'): bool {

		$fw = new \FailWatch();
		$e->build(['quotationMinimum'], [$key => $value], new \PropertyList('update'));

		return $fw->ok();

	}

	/**
	 * addAfterCheck s'ajoute : le schéma refuse 51 même si la règle ajoutée l'accepterait, la
	 * règle ajoutée refuse 49 que le schéma accepterait, et 50 passe les deux.
	 */
	public function testAddAfterCheckKeepsTheSchema(): void {

		$e = new ProbeDeclareAddAfterCheck();

		$this->assertTrue($this->accepts($e, 50), '50 : dans les bornes et pair');
		$this->assertEquals(50, $e['quotationMinimum'], 'la valeur acceptée est posée sur l\'élément');
		$this->assertFalse($this->accepts($e, 52), '52 : pair mais hors bornes, le schéma refuse');
		$this->assertFalse($this->accepts($e, 49), '49 : dans les bornes mais impair, la règle ajoutée refuse');

	}

	/**
	 * replaceCheck remplace, délibérément : 52 passe.
	 */
	public function testReplaceCheckReplacesTheSchema(): void {

		$e = new ProbeDeclareReplaceCheck();

		$this->assertTrue($this->accepts($e, 52), '52 : hors bornes, mais le contrôle du schéma est remplacé');

	}

	/**
	 * Le nom d'une étape ajoutée est la clé de son échec, telle qu'Alert.u.php la lira.
	 */
	public function testAddedStepNamesItsFailure(): void {

		$fw = new \FailWatch();
		new ProbeDeclareAddAfterCheck()->build(['quotationMinimum'], ['quotationMinimum' => 49], new \PropertyList('update'));

		$names = array_map(fn($fail) => $fail[1], $fw->get());

		$this->assertEquals(['Community::quotationMinimum.even'], $names);

	}

	/**
	 * Une closure déclarée dans un static reçoit l'élément en $this au moment de l'appel.
	 */
	public function testThisIsBoundToTheElement(): void {

		$e = new ProbeDeclareThis(['sections' => 10]);

		$this->assertTrue($this->accepts($e, 10), '10 >= sections (10)');
		$this->assertFalse($this->accepts($e, 9), '9 < sections (10) : la closure a bien lu $this');

	}

	/**
	 * Une étape et une condition écrites `static` n'ont pas de $this à recevoir : elles se jouent telles
	 * quelles, sans avertissement de PHP.
	 */
	public function testStaticStepsArePlayedAsTheyAre(): void {

		$warnings = [];

		set_error_handler(function(int $errno, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {

			$isEvenAccepted = $this->accepts(new ProbeDeclareStatic(), 10);
			$isOddAccepted = $this->accepts(new ProbeDeclareStatic(), 9);

			$fw = new \FailWatch();
			new ProbeDeclareStatic()->build(['quotationMinimum'], [], new \PropertyList('create'));

		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings, 'une étape statique a fait avertir PHP');
		$this->assertTrue($isEvenAccepted, 'l\'étape statique refuse 10');
		$this->assertFalse($isOddAccepted, 'l\'étape statique ne refuse pas 9');
		$this->assertEquals(['Community::quotationMinimum.required'], array_map(fn($fail) => $fail[1], $fw->get()), 'la condition statique n\'a pas été lue');

	}

	/**
	 * Une étape écrite dans la méthode d'un objet garde cet objet pour $this : build() ne lui donne pas l'élément.
	 */
	public function testAStepKeepsItsOwnObject(): void {

		$this->assertTrue($this->accepts(new ProbeDeclareOwnObject(), 10), 'l\'étape refuse un multiple de 5');
		$this->assertFalse($this->accepts(new ProbeDeclareOwnObject(), 9), 'l\'étape ne refuse pas 9');

	}

	/**
	 * Une étape écrite dans une autre classe lit les constantes de cette classe par `self::`, pas celles de l'élément.
	 */
	public function testAStepKeepsItsOwnClass(): void {

		$fw = new \FailWatch();
		new ProbeDeclareOwnClass()->build(['line'], ['line' => 11], new \PropertyList('update'));

		$this->assertEquals(['ErrorTrace::line.limit'], array_map(fn($fail) => $fail[1], $fw->get()), 'l\'étape n\'a pas lu la limite de sa classe');

	}

	/**
	 * Une étape qui lève PropertySkip abandonne la propriété avant son `set` : la propriété n'a pas reçu
	 * sa valeur, elle ne doit pas se dire construite. Sinon une étape suivante qui lit `isBuilt()` puis
	 * la valeur trouve une clé absente (journal\Operation, accountLabel qui lisait accountNumber sur
	 * une écriture sans date, le 26/09/2026).
	 */
	public function testSkippedPropertyIsNotBuilt(): void {

		$e = new ProbeDeclareSkip();
		$l = new \PropertyList('update');

		$e->build(['line'], ['line' => 10], $l);

		$this->assertFalse($l->isBuilt('line'), 'une propriété abandonnée n\'est pas construite');
		$this->assertFalse($e->offsetExists('line'), 'contrôle du contrôle : son set n\'a pas tourné');

		$e = new ProbeDeclareSkip();
		$l = new \PropertyList('update');

		$e->build(['file', 'line'], ['file' => 'Data.php', 'line' => 10], $l);

		$this->assertTrue($l->isBuilt('line'), 'sans abandon, la propriété est construite');
		$this->assertEquals(10, $e['line']);

	}

	/**
	 * replaceArgument choisit la clé lue dans l'entrée, une fois, et ne tourne pas dans la chaîne.
	 */
	public function testReplaceArgumentReadsAnotherKeyOnce(): void {

		ProbeDeclareArgument::$argumentCalls = 0;

		$e = new ProbeDeclareArgument();

		$this->assertTrue($this->accepts($e, 20, 'minimum'), 'la valeur est lue sous la clé choisie');
		$this->assertEquals(20, $e['quotationMinimum']);
		$this->assertEquals(1, ProbeDeclareArgument::$argumentCalls, 'l\'argument ne tourne qu\'une fois, à l\'étape 0');

	}

	/**
	 * Le pipeline d'une classe se déclare une fois : plusieurs build() ne rappellent pas properties().
	 */
	public function testPropertiesIsDeclaredOncePerClass(): void {

		$before = ProbeDeclareAddAfterCheck::$declaredTimes;

		$e = new ProbeDeclareAddAfterCheck();
		$this->accepts($e, 10);
		$this->accepts($e, 12);
		$this->accepts(new ProbeDeclareAddAfterCheck(), 14);

		$this->assertTrue(ProbeDeclareAddAfterCheck::$declaredTimes <= max(1, $before), 'properties() n\'est appelée qu\'une fois par classe');

	}

	/**
	 * Un nom d'étape réservé ou déjà pris est refusé à la déclaration, pas à l'exécution.
	 */
	public function testStepNamesAreGuarded(): void {

		$this->assertThrows(fn() => new \Property('x')->addAfterCheck('check', fn() => TRUE), 'Property \'x\': \'check\' is reserved or invalid as a step name');
		$this->assertThrows(fn() => new \Property('x')->addAfterCheck('a', fn() => TRUE)->addAfterCast('a', fn() => TRUE), 'Property \'x\': step \'a\' is declared twice');
		$this->assertThrows(fn() => new \Property('x')->replaceCheck(fn() => TRUE)->replaceCheck(fn() => TRUE), 'Property \'x\': check is replaced twice');

	}

	/**
	 * required() juge l'entrée avant le cast : absente, NULL, vide ou faite d'espaces, elle est refusée
	 * sous `propriete.required`, même là où le cast l'aurait ramenée à une valeur acceptée.
	 */
	public function testRequiredJudgesTheRawInput(): void {

		$refused = function(array $input, string $for = 'update'): array {

			$fw = new \FailWatch();
			new ProbeDeclareRequired()->build(['quotationRegion'], $input, new \PropertyList($for));

			return array_map(fn($fail) => $fail[1], $fw->get());

		};

		$this->assertEquals(['Community::quotationRegion.required'], $refused([]), 'absente');
		$this->assertEquals(['Community::quotationRegion.required'], $refused(['quotationRegion' => NULL]), 'NULL');
		$this->assertEquals(['Community::quotationRegion.required'], $refused(['quotationRegion' => '']), 'vide');
		$this->assertEquals(['Community::quotationRegion.required'], $refused(['quotationRegion' => '  ']), 'des espaces, que le cast aurait ramenés à NULL');
		$this->assertEquals(['Community::quotationRegion.required'], $refused(['quotationRegion' => "\u{A0}\u{200B}"]), 'des blancs Unicode, que le cast retire aussi');
		$this->assertEquals([], $refused(['quotationRegion' => 'bretagne']), 'une valeur passe');

		$e = new ProbeDeclareRequired();
		$fw = new \FailWatch();
		$e->build(['sections'], [], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), 'hors de la condition, un champ absent passe comme avant');
		$this->assertEquals(0, $e['sections'], 'contrôle du contrôle : le cast l\'a ramené à 0, qu\'une étape après lui ne distinguerait pas d\'une saisie');

		$fw = new \FailWatch();
		new ProbeDeclareRequired()->build(['sections'], [], new \PropertyList('create'));

		$this->assertEquals(['Community::sections.required'], array_map(fn($fail) => $fail[1], $fw->get()), 'sous la condition, le même champ absent est refusé');

		$e = new ProbeDeclareRequired();
		$fw = new \FailWatch();
		$e->build(['sections'], ['sections' => '0'], new \PropertyList('create'));

		$this->assertTrue($fw->ok(), 'sous la condition, un zéro saisi passe');
		$this->assertEquals(0, $e['sections']);

	}

	/**
	 * La condition de required(), déclarée dans un properties() statique, lit l'élément construit comme
	 * toute autre étape.
	 */
	public function testRequiredConditionReadsTheElement(): void {

		$fw = new \FailWatch();
		new ProbeDeclareRequired()->build(['learningVat'], [], new \PropertyList('update'));

		$this->assertEquals(['Community::learningVat.required'], array_map(fn($fail) => $fail[1], $fw->get()), 'un élément neuf doit la porter');

		$fw = new \FailWatch();
		new ProbeDeclareRequired(['id' => 1])->build(['learningVat'], [], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), 'un élément enregistré peut s\'en passer');

	}

	public function testRequiredIsDeclaredOnce(): void {

		$this->assertThrows(fn() => new \Property('x')->required()->required(), 'Property \'x\': step \'required\' is declared twice');
		$this->assertThrows(fn() => new \Property('x')->required()->addAfterCheck('required', fn() => TRUE), 'Property \'x\': step \'required\' is declared twice');
		$this->assertThrows(fn() => new \Property('x')->addBeforeCast('required', fn() => TRUE)->required(), 'Property \'x\': step \'required\' is declared twice');

		$this->assertEquals(
			['q.required' => 'declared', 'q.trim' => 'declared', 'q.cast' => 'default', 'q.check' => 'default', 'q.set' => 'default', 'q.end' => 'default'],
			new \Property('q')->addBeforeCast('trim', fn() => TRUE)->required()->chain(TRUE),
			'required passe avant toute étape, quel que soit l\'ordre de déclaration'
		);

	}

	/**
	 * Les refus de la construction d'une seule valeur, sous une clé d'API sauf `$origin` contraire.
	 */
	private function getRefused(\Element $e, string $property, mixed $value, string $for = 'update', ?string $origin = 'api'): array {

		$fw = new \FailWatch();
		$e->build([$property], [$property => $value], new \PropertyList($for, $origin));

		return array_map(fn($fail) => $fail[1], $fw->get());

	}

	/**
	 * refuseReplaced() : une valeur postée que la construction a remplacée est refusée, sauf nulle, vide,
	 * égale à celle qui s'écrit ou, en modification, égale à celle qui est enregistrée.
	 */
	public function testReplacedValueIsRefused(): void {

		$refused = ['Community::quotationMinimum.unavailable'];
		$get = fn(): ProbeDeclareReplaced => new ProbeDeclareReplaced(['quotationMinimum' => 20]);

		$e = $get();

		$this->assertEquals($refused, $this->getRefused($e, 'quotationMinimum', 30), 'ni 10, qui s\'écrit, ni 20, qui est enregistrée');
		$this->assertEquals(20, $e['quotationMinimum'], 'le refus précède le set');

		$e = $get();

		$this->assertEquals([], $this->getRefused($e, 'quotationMinimum', NULL), 'nulle');
		$this->assertEquals(10, $e['quotationMinimum'], 'contrôle du contrôle : la construction a bien remplacé la valeur');

		$this->assertEquals([], $this->getRefused($get(), 'quotationMinimum', 10), 'celle qui s\'écrit');
		$this->assertEquals([], $this->getRefused($get(), 'quotationMinimum', 20), 'celle qui est enregistrée');

		$e = $get();

		$this->assertEquals([], $this->getRefused($e, 'quotationMinimum', 30, origin: NULL), 'à l\'écran');
		$this->assertEquals(10, $e['quotationMinimum']);

		$this->assertEquals([], $this->getRefused($get(), 'quotationMinimum', 30, origin: 'import'), 'à l\'import');

	}

	/**
	 * Une création n'a rien d'enregistré : seule la valeur qui s'écrit passe, sans lire l'élément. En
	 * modification, une propriété que la route n'a pas chargée lève, au lieu de refuser la valeur lue.
	 */
	public function testReplacedValueReadsTheStoredOne(): void {

		$this->assertEquals([], $this->getRefused(new ProbeDeclareReplaced(), 'quotationMinimum', 10, 'create'));
		$this->assertEquals(['Community::quotationMinimum.unavailable'], $this->getRefused(new ProbeDeclareReplaced(), 'quotationMinimum', 20, 'create'));
		$this->assertEquals(['Community::quotationMinimum.unavailable'], $this->getRefused(new ProbeDeclareReplaced(['quotationMinimum' => 20]), 'quotationMinimum', 20, 'create'), 'une valeur posée sur l\'élément neuf n\'est pas enregistrée');

		$this->assertThrows(fn() => $this->getRefused(new ProbeDeclareReplaced(), 'quotationMinimum', 20), 'Property quotationMinimum of Element dev\ProbeDeclareReplaced is not set');

	}

	/**
	 * L'absence se juge sur l'entrée : le cast la ramène à 0 sur une colonne non nullable, et 0 posté
	 * est une valeur.
	 */
	public function testReplacedValueTellsNullFromZero(): void {

		$get = fn(): ProbeDeclareReplaced => new ProbeDeclareReplaced(['sections' => 3]);

		$this->assertEquals([], $this->getRefused($get(), 'sections', NULL), 'nulle');
		$this->assertEquals(['Community::sections.unavailable'], $this->getRefused($get(), 'sections', 0), 'zéro');

	}

	/**
	 * Un texte vide ou fait d'espaces est une absence, que le cast ramène à NULL : le champ que la
	 * construction remplit ne le refuse pas.
	 */
	public function testReplacedValueTellsEmptyFromText(): void {

		foreach(['', '   '] as $empty) {

			$e = new ProbeDeclareReplaced(['quotationRegion' => 'OCCITANIE']);

			$this->assertEquals([], $this->getRefused($e, 'quotationRegion', $empty), json_encode($empty));
			$this->assertEquals('BRETAGNE', $e['quotationRegion'], json_encode($empty).', contrôle du contrôle : la construction a bien rempli le champ');

		}

	}

	/**
	 * La valeur postée est celle que build() a convertie : lue sous la clé de replaceArgument(), et
	 * gardée d'avant les étapes, qui peuvent la modifier sur place.
	 */
	public function testReplacedValueIsTheCastOne(): void {

		$fw = new \FailWatch();
		new ProbeDeclareReplaced(['quotationTrimHigh' => 20])->build(['quotationTrimHigh'], ['trim' => 30, 'quotationTrimHigh' => 10], new \PropertyList('update', 'api'));

		$this->assertEquals(['Community::quotationTrimHigh.unavailable'], array_map(fn($fail) => $fail[1], $fw->get()), 'la clé de replaceArgument(), pas celle de la propriété');

		$this->assertEquals([], $this->getRefused(new ProbeDeclareReplaced(['quotationRatioHigh' => 3.0]), 'quotationRatioHigh', '2,5'), 'un nombre écrit à la française');
		$this->assertEquals([], $this->getRefused(new ProbeDeclareReplaced(['quotationMinimum' => 20]), 'quotationMinimum', '20'), 'un nombre écrit en texte');

		$staff = ProbeDeclareReplaced::STAFF;
		$member = ProbeDeclareReplaced::MEMBER;

		$this->assertEquals(['Community::shareProduction.unavailable'], $this->getRefused(new ProbeDeclareReplaced(['shareProduction' => new \Set($member)]), 'shareProduction', [$staff, $member]), 'une valeur retirée du Set sur place');

	}

	/**
	 * Une seule règle de comparaison, ModuleApi::isSameValue() : l'arrondi des nombres, une référence par
	 * son identifiant, un Set par sa somme.
	 */
	public function testReplacedValueIsCompared(): void {

		$get = fn(): ProbeDeclareReplaced => new ProbeDeclareReplaced([
			'quotationRatioHigh' => 3.0,
			'structure' => ProbeDeclareReplaced::getStructure(7),
			'shareProduction' => new \Set([ProbeDeclareReplaced::STAFF, ProbeDeclareReplaced::MEMBER]),
		]);

		$this->assertEquals([], $this->getRefused($get(), 'quotationRatioHigh', 2.50001), 'sous la quatrième décimale');
		$this->assertEquals([], $this->getRefused($get(), 'quotationRatioHigh', 3), 'entier posté, décimal enregistré');
		$this->assertEquals(['Community::quotationRatioHigh.unavailable'], $this->getRefused($get(), 'quotationRatioHigh', 2.501));

		$this->assertEquals([], $this->getRefused($get(), 'structure', 5), 'la référence qui s\'écrit');
		$this->assertEquals([], $this->getRefused($get(), 'structure', ['id' => 7]), 'la référence enregistrée');
		$this->assertEquals(['Community::structure.unavailable'], $this->getRefused($get(), 'structure', 6));

		$this->assertEquals([], $this->getRefused($get(), 'shareProduction', [ProbeDeclareReplaced::MEMBER]), 'le Set qui s\'écrit');
		$this->assertEquals([], $this->getRefused($get(), 'shareProduction', [ProbeDeclareReplaced::MEMBER, ProbeDeclareReplaced::STAFF]), 'le Set enregistré, dans un autre ordre');

		$this->assertTrue(\ModuleApi::isSameValue(new ProbeDeclareReplaced(), NULL), 'aucune référence');
		$this->assertFalse(\ModuleApi::isSameValue(new ProbeDeclareReplaced(['id' => 5]), NULL));
		$this->assertTrue(\ModuleApi::isSameValue(new \Set(0), NULL), 'aucune valeur cochée');
		$this->assertFalse(\ModuleApi::isSameValue(new \Set(1), NULL));

		// Une étape ou une closure qui rend un identifiant ou une liste diffère, sans lever
		$this->assertFalse(\ModuleApi::isSameValue(new ProbeDeclareReplaced(['id' => 5]), 5));
		$this->assertFalse(\ModuleApi::isSameValue(new ProbeDeclareReplaced(), 0));
		$this->assertFalse(\ModuleApi::isSameValue(new \Set(1), [1]));
		$this->assertFalse(\ModuleApi::isSameValue(new \Set(0), []));

		// Dans l'autre sens aussi : le JSON d'un Set est `{}`, que la liste vide valait
		$this->assertFalse(\ModuleApi::isSameValue([], new \Set(3)));
		$this->assertFalse(\ModuleApi::isSameValue([1], new \Set(1)));
		$this->assertFalse(\ModuleApi::isSameValue(5, new ProbeDeclareReplaced(['id' => 5])));
		$this->assertFalse(\ModuleApi::isSameValue(NULL, new \Set(1)));
		$this->assertTrue(\ModuleApi::isSameValue(NULL, new \Set(0)), 'aucune valeur cochée');
		$this->assertTrue(\ModuleApi::isSameValue(NULL, new ProbeDeclareReplaced()), 'aucune référence');

	}

	/**
	 * Un texte que la construction réécrit dans une autre casse, sans ses espaces ou sans ses caractères
	 * invisibles n'est pas remplacé. Cette tolérance ne vaut ni pour la valeur enregistrée, que le client
	 * renvoie telle qu'il l'a lue, ni hors de l'étape : une clé que la route n'écrit pas se compare à
	 * l'identique.
	 */
	public function testReplacedTextIgnoresCaseAndInvisible(): void {

		$get = fn(): ProbeDeclareReplaced => new ProbeDeclareReplaced(['quotationRegion' => 'OCCITANIE']);

		$this->assertEquals([], $this->getRefused($get(), 'quotationRegion', 'Bre tagne'));

		foreach([
			'espace insécable' => "\u{A0}", 'espace de largeur nulle' => "\u{200B}", 'gluon de mots' => "\u{2060}", 'marque d\'ordre des octets' => "\u{FEFF}",
			'premier contrôle de sens' => "\u{202A}", 'sens forcé' => "\u{202E}", 'sens isolé' => "\u{2066}", 'dernier contrôle de sens' => "\u{2069}", 'caractère nul' => "\0"
		] as $name => $invisible) {
			$this->assertEquals([], $this->getRefused($get(), 'quotationRegion', 'Bre'.$invisible.'tagne'), $name);
		}

		$this->assertEquals(['Community::quotationRegion.unavailable'], $this->getRefused($get(), 'quotationRegion', 'Bre-tagne'), 'un caractère visible de plus');
		$this->assertEquals(['Community::quotationRegion.unavailable'], $this->getRefused($get(), 'quotationRegion', "Bre\u{200D}tagne"), 'un liant, dont la perte défait un emoji composé');

		$this->assertEquals([], $this->getRefused($get(), 'quotationRegion', 'OCCITANIE'), 'la valeur enregistrée');
		$this->assertEquals(['Community::quotationRegion.unavailable'], $this->getRefused($get(), 'quotationRegion', 'Occitanie'), 'la valeur enregistrée, que le client n\'a pas lue ainsi');
		$this->assertEquals(['Community::quotationRegion.unavailable'], $this->getRefused($get(), 'quotationRegion', 'Normandie'));

		$this->assertFalse(\ModuleApi::isSameValue('Bretagne', 'BRETAGNE'));
		$this->assertFalse(\ModuleApi::isSameValue('Bre tagne', 'Bretagne'));

	}

	/**
	 * Une clé nulle et une clé absente se valent, que la construction ajoute l'une ou retire l'autre. Une
	 * clé envoyée avec une valeur puis effacée est un écart, comme un rang nul d'une liste.
	 */
	public function testReplacedObjectIgnoresNullKeys(): void {

		$get = fn(): ProbeDeclareReplaced => new ProbeDeclareReplaced(['dose' => ['value' => 9.0, 'unit' => 'kg', 'water' => NULL]]);

		$this->assertEquals([], $this->getRefused($get(), 'dose', ['value' => 2, 'unit' => 'l']), 'la clé absente se relit nulle');
		$this->assertEquals([], $this->getRefused($get(), 'dose', ['unit' => 'kg', 'value' => 9]), 'l\'objet enregistré, sans sa clé nulle');
		$this->assertEquals([], $this->getRefused($get(), 'dose', ['value' => 2, 'unit' => 'l', 'water' => NULL]), 'toutes les clés');
		$this->assertEquals([], $this->getRefused($get(), 'dose', ['value' => '2', 'unit' => 'l']), 'un nombre écrit en texte');
		$this->assertEquals(['Community::dose.unavailable'], $this->getRefused($get(), 'dose', ['value' => 2, 'unit' => 'l', 'water' => 300]), 'une clé effacée');
		$this->assertEquals(['Community::dose.unavailable'], $this->getRefused($get(), 'dose', ['value' => 2]), 'une clé absente que la construction remplit');

		$get = fn(): ProbeDeclareReplaced => new ProbeDeclareReplaced(['doseKnown' => ['value' => 9]]);

		$this->assertEquals([], $this->getRefused($get(), 'doseKnown', ['value' => 2, 'water' => NULL]), 'une clé nulle que la construction retire');
		$this->assertEquals(['Community::doseKnown.unavailable'], $this->getRefused($get(), 'doseKnown', ['value' => 2, 'water' => 300]), 'une clé remplie que la construction retire');
		$this->assertEquals(['Community::references.unavailable'], $this->getRefused(new ProbeDeclareReplaced(['references' => [5]]), 'references', [6, 5, NULL]), 'un rang nul d\'une liste n\'est pas une clé');

		$this->assertFalse(\ModuleApi::isSameValue(['value' => 2], ['value' => 2, 'water' => NULL]), 'hors de l\'étape, une clé absente reste un écart');

	}

	/**
	 * Une liste de références se compare par ses identifiants, dans leur ordre : une référence écartée est
	 * un écart.
	 */
	public function testReplacedReferencesAreComparedByIds(): void {

		$get = fn(): ProbeDeclareReplaced => new ProbeDeclareReplaced(['references' => [5, 7]]);

		$this->assertEquals([], $this->getRefused($get(), 'references', [6, 5]), 'toutes gardées');
		$this->assertEquals([], $this->getRefused($get(), 'references', ['6', '5']), 'écrites en texte');
		$this->assertEquals([], $this->getRefused($get(), 'references', [5, 7]), 'celles qui sont enregistrées');
		$this->assertEquals(['Community::references.unavailable'], $this->getRefused($get(), 'references', [5, 6, 7]), 'une référence écartée');
		$this->assertEquals(['Community::references.unavailable'], $this->getRefused($get(), 'references', [7, 5]), 'dans un autre ordre');

	}

	/**
	 * La closure de refuseReplaced() rend la valeur qu'un Lib déduira après la construction, qui laisse
	 * ici la valeur postée telle quelle. Elle lit l'élément et la liste comme toute autre étape.
	 */
	public function testReplacedValueCanBeDerived(): void {

		$get = fn(): ProbeDeclareReplaced => new ProbeDeclareReplaced(['sections' => 3, 'learningVat' => 2]);

		$this->assertEquals([], $this->getRefused($get(), 'learningVat', 3), 'la valeur déduite');
		$this->assertEquals([], $this->getRefused($get(), 'learningVat', 2), 'la valeur enregistrée');
		$this->assertEquals([], $this->getRefused($get(), 'learningVat', NULL), 'nulle');
		$this->assertEquals(['Community::learningVat.unavailable'], $this->getRefused($get(), 'learningVat', 4), 'une autre, que build() poserait');
		$this->assertEquals([], $this->getRefused($get(), 'learningVat', 1, 'create'));

		foreach(['quotationMargin', 'quotationTrimLow'] as $property) {
			$this->assertEquals([], $this->getRefused(new ProbeDeclareReplaced([$property => 7]), $property, 5), $property.' : la valeur déduite sans $this');
			$this->assertEquals(['Community::'.$property.'.unavailable'], $this->getRefused(new ProbeDeclareReplaced([$property => 7]), $property, 6), $property.' : une autre');
		}

	}

	/**
	 * L'étape vient après toutes les autres et avant le set, et ne se déclare qu'une fois. Un module qui
	 * ne la déclare pas garde son étape `unavailable` à lui.
	 */
	public function testReplacedStepIsDeclaredOnce(): void {

		$this->assertThrows(fn() => new \Property('x')->refuseReplaced()->refuseReplaced(), 'Property \'x\': step \'unavailable\' is declared twice');
		$this->assertThrows(fn() => new \Property('x')->refuseReplaced()->addAfterCheck('unavailable', fn() => TRUE), 'Property \'x\': step \'unavailable\' is declared twice');
		$this->assertThrows(fn() => new \Property('x')->addAfterCheck('unavailable', fn() => TRUE)->refuseReplaced(), 'Property \'x\': step \'unavailable\' is declared twice');

		$this->assertEquals(
			['q.cast' => 'default', 'q.check' => 'default', 'q.even' => 'declared', 'q.unavailable' => 'default', 'q.set' => 'default', 'q.end' => 'default'],
			new \Property('q')->refuseReplaced()->addAfterCheck('even', fn() => TRUE)->chain(TRUE)
		);

		$this->assertEquals(
			['q.cast' => 'default', 'q.check' => 'default', 'q.unavailable' => 'declared', 'q.set' => 'default', 'q.end' => 'default'],
			new \Property('q')->addAfterCheck('unavailable', fn() => TRUE)->chain(TRUE)
		);

	}

	/**
	 * Le refus porte le message commun de l'API, ou celui du package quand son `Alert.u.php` en a un.
	 */
	public function testReplacedValueHasItsMessage(): void {

		$getMessage = function(\Element $e, string $property, mixed $value): ?string {

			$fw = new \FailWatch();
			$e->build([$property], [$property => $value], new \PropertyList('update', 'api'));

			return \ApiRoute::getResourceErrors($fw)[0]['message'] ?? NULL;

		};

		$message = \api\AlertUi::getError('Api::property.unavailable', ['property' => 'quotationMinimum']);

		$this->assertTrue(str_contains($message, 'quotationMinimum'), 'contrôle du contrôle : le message commun existe et nomme la propriété');
		$this->assertEquals($message, $getMessage(new ProbeDeclareReplaced(['quotationMinimum' => 20]), 'quotationMinimum', 30));

		$message = \product\AlertUi::getError('Product::variety.unavailable', []);

		$this->assertTrue($message !== NULL, 'contrôle du contrôle : le package a son message');
		$this->assertEquals($message, $getMessage(new \product\Product(['profile' => \product\Product::FOOD, 'variety' => NULL]), 'variety', 'Cerise'));

	}

	/**
	 * Un second ->property() sur le même nom complète la même description (une boucle sur une
	 * constante, puis la description propre) : c'est l'étape, pas la propriété, qui ne se pose qu'une fois.
	 */
	public function testPropertyCanBeReopened(): void {

		$l = new \PropertyList();
		$l->property('q')->addBeforeCast('variant', fn() => TRUE);
		$l->property('q')->replaceCheck(fn() => TRUE);

		$this->assertEquals(['q.variant' => 'declared', 'q.cast' => 'default', 'q.check' => 'declared', 'q.set' => 'default', 'q.end' => 'default'], $l->getDeclared('q')->chain(TRUE));
		$this->assertThrows(fn() => $l->property('q')->replaceCheck(fn() => TRUE), 'Property \'q\': check is replaced twice');

	}

	/**
	 * \Test::assertException() attend une exception déjà attrapée ; ici on veut prouver qu'un
	 * geste lève, avec ce message.
	 */
	private function assertThrows(\Closure $act, string $message): void {

		try {
			$act();
		} catch(\Exception $e) {
			$this->assertEquals($message, $e->getMessage());
			return;
		}

		$this->assertFail('Aucune exception levée, attendu : '.$message);

	}

	/**
	 * La chaîne compilée dit, clé par clé, ce qui est défaut et ce qui est déclaré : un check
	 * remplacé devient « declared », un ajouté laisse le schéma en « default ».
	 */
	public function testChainTellsDefaultFromDeclared(): void {

		$added = new \Property('q');
		$added->addAfterCheck('even', fn() => TRUE);

		$this->assertEquals(
			['q.cast' => 'default', 'q.check' => 'default', 'q.even' => 'declared', 'q.set' => 'default', 'q.end' => 'default'],
			$added->chain(TRUE)
		);

		$replaced = new \Property('q');
		$replaced->replaceCheck(fn() => TRUE)->addBeforeCast('trim', fn() => TRUE);

		$this->assertEquals(
			['q.trim' => 'declared', 'q.cast' => 'default', 'q.check' => 'declared', 'q.set' => 'default', 'q.end' => 'default'],
			$replaced->chain(TRUE)
		);

		$pseudo = new \Property('virtual');
		$pseudo->addAfterCheck('present', fn() => TRUE);

		$this->assertEquals(['virtual.present' => 'declared'], $pseudo->chain(FALSE), 'une pseudo-propriété n\'a pas de défauts');

	}

}
?>
