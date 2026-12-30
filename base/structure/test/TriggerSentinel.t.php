<?php
namespace structure;

/**
 * Un test pose et retire un déclencheur par `createTrigger()` et `dropTrigger()` de `TriggerFixture`, jamais par un
 * `CREATE TRIGGER` ou un `DROP TRIGGER` à lui.
 *
 * Écrite à la main, l'instruction attend sans limite que la table se libère, et les requêtes de la dev sur cette table
 * attendent derrière elle. Le trait borne cette attente, et refuse de valider la transaction qu'il trouve ouverte.
 *
 * L'inventaire est chaque chaîne d'un fichier de `test/` qui porte l'une de ces deux instructions, hors des sentinelles,
 * que `getPhpTokens()` écarte. Le trait est le témoin : la passe doit y trouver les deux qu'il écrit.
 *
 * Ne voit pas une instruction assemblée par morceaux (`'CREATE '.'TRIGGER'`, `"DROP {$object}"`), ni celle d'un script
 * qu'un test lance, ni une autre instruction de structure (`ALTER TABLE`), qui attend de la même façon.
 *
 * Lancement : dev/test package=structure file=TriggerSentinel
 */
class TriggerSentinelTest extends \dev\SentinelTest {

	const RULE = 'trigger';

	const TOOL = 'base/structure/test/TriggerFixture.php';

	const WORDS = ['trigger'];

	/** Les lignes trouvées dans le trait. */
	private array $witness = [];

	public function init(): void {

		foreach($this->getPhpTokens(self::WORDS) as $file => $tokens) {

			if($file === self::TOOL) {
				$this->witness = self::findStatements($tokens);
			} else if(str_contains($file, '/test/')) {
				$this->addFound(self::RULE, $file, self::findStatements($tokens));
			}

		}

	}

	public function testTriggersGoThroughTheTool(): void {
		$this->assertRatchet(self::RULE, [], 'déclencheur posé ou retiré par une instruction écrite dans le test, qui arrête les requêtes de la dev sur la table tant qu\'une autre connexion la tient (le code fait foi : passer par `createTrigger()` et `dropTrigger()` du trait `\structure\TriggerFixture`, chargé par `require_once` depuis '.self::TOOL.')');
	}

	public function testTheToolIsFound(): void {
		$this->assertEquals(2, count($this->witness), 'la passe lit '.self::TOOL.' et y trouve la pose et le retrait : lignes '.implode(', ', $this->witness));
	}

	public function testScanKnowsHowToFind(): void {

		foreach([
			'$pdo->exec(\'CREATE TRIGGER \'.$base.\'.zzName BEFORE INSERT ON t FOR EACH ROW SET @a = 1\');',
			'$pdo->exec("DROP TRIGGER IF EXISTS {$base}.zzName");',
			'$pdo->exec("SET @a = \'$value\'; drop trigger zzName");',
			'$pdo->exec(\'CREATE DEFINER = CURRENT_USER TRIGGER zzName BEFORE INSERT ON t FOR EACH ROW SET @a = 1\');',
			"\$sql = <<<SQL\nCREATE\n\tTRIGGER zzName BEFORE INSERT ON t FOR EACH ROW SET @a = 1\nSQL;",
		] as $code) {
			$this->assertEquals(1, count(self::findStatements(\dev\SentinelLib::getTokens("<?php\n".$code))), 'le balayage trouve `'.$code.'`');
		}

		foreach([
			'// CREATE TRIGGER zzName',
			'$this->createTrigger($model, self::TRIGGER, \'INSERT\', $body);',
			'$pdo->query(\'SELECT COUNT(*) FROM information_schema.TRIGGERS\');',
			'$message = \'le déclencheur (trigger) que le test crée\';',
			'$pdo->exec(\'CREATE TABLE zzTrigger (id INT)\');',
		] as $code) {
			$this->assertEquals([], self::findStatements(\dev\SentinelLib::getTokens("<?php\n".$code)), 'le balayage laisse `'.$code.'`');
		}

	}

	/** @return int[] Les lignes des chaînes qui posent ou retirent un déclencheur */
	private static function findStatements(array $tokens): array {

		$lines = [];

		foreach($tokens as [$type, $text, $line]) {

			if(
				in_array($type, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], TRUE) and
				preg_match('/\b(CREATE(\s+DEFINER\s*=\s*\S+)?|DROP)\s+TRIGGER\b/i', $text) === 1
			) {
				$lines[] = $line;
			}

		}

		return $lines;

	}

}
?>
