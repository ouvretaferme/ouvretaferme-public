<?php
namespace dev;

/**
 * Une liste au choix obligatoire se déclare par `required`, jamais par `mandatory`.
 *
 * `FormUi::select()` lisait `mandatory` et ne le lit plus : la clé part en attribut HTML sans effet, la liste
 * garde son « < Choisir > », et la personne peut envoyer un choix vide. Rien ne lève, et l'écran a l'air juste
 * tant qu'une valeur est déjà choisie.
 *
 * Est relevée la clé écrite dans un fichier de présentation, `['mandatory' => …]` comme `['mandatory'] = …`. Une
 * lecture (`$setting['mandatory']`) ne l'est pas : la clé est aussi une donnée des notifications.
 *
 * Lancement : dev/test package=dev file=FormAttributeSentinel
 */
class FormAttributeSentinelTest extends SentinelTest {

	const RULE_MANDATORY = 'mandatory';

	/**
	 * Les listes qui attendent encore leur `required`, en nombre par fichier.
	 *
	 * @var array<string, int>
	 */
	const DECLARED = [
		'accounting/journal/ui/PatternLine.u.php' => 1,
	];

	public function init(): void {

		foreach($this->getPhpTokens([self::RULE_MANDATORY]) as $file => $tokens) {

			if(self::isPresentation($file)) {
				$this->addFound(self::RULE_MANDATORY, $file, self::scan($tokens));
			}

		}

	}

	/**
	 * Les lignes où la clé est écrite, dans les jetons de `SentinelLib::getTokens()`.
	 *
	 * @return int[]
	 */
	private static function scan(array $tokens): array {

		$lines = [];

		foreach($tokens as $index => [$type, $text, $line]) {

			if($type !== T_CONSTANT_ENCAPSED_STRING or substr($text, 1, -1) !== self::RULE_MANDATORY) {
				continue;
			}

			$next = $tokens[$index + 1][0] ?? NULL;

			if(
				$next === T_DOUBLE_ARROW or
				($next === ']' and ($tokens[$index + 2][0] ?? NULL) === '=')
			) {
				$lines[] = $line;
			}

		}

		return $lines;

	}

	/** Le scanner trouve les deux écritures de la clé, et laisse la lecture. */
	public function testScannerFindsTheKeyWritten(): void {

		$lines = self::scan(SentinelLib::getTokens(<<<'PHP'
			<?php
			$h = $form->select('season', $seasons, NULL, ['mandatory' => TRUE]);
			$d->attributes["mandatory"] = TRUE;
			$h = $form->select('season', $seasons, NULL, ['required' => TRUE]);
			$isLocked = ($setting['mandatory'] and $setting['locked']);
			$isMandatory = ($setting['mandatory'] === TRUE);
			PHP));

		$this->assertEquals([2, 3], $lines);

	}

	public function testRequiredIsTheOnlyName(): void {
		$this->assertRatchet(self::RULE_MANDATORY, self::DECLARED, 'attribut « mandatory » posé sur un champ, que FormUi ne lit pas : écrire « required », sans quoi la liste propose encore « < Choisir > »');
	}

}
?>
