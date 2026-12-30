<?php
namespace scene;

/**
 * Le lancement de node par les tests qui éprouvent un script hors du navigateur : ceux de ce package,
 * ceux du bourg, et ceux des autres packages qui chargent leur JS sous node.
 *
 * La classe est abstraite pour que l'exécuteur la saute. Son unique méthode est statique, et non
 * héritée d'un parent commun, parce qu'une classe PHP n'a qu'un parent et qu'un test qui lance node
 * peut en avoir besoin d'un autre : `PlacesTest`, `ResultTest` et `SceneOperationsTest` du bourg héritent
 * ainsi de `\account\AccountingTest`. L'appelant se passe donc en premier argument, et c'est sur lui que
 * tombent les deux échecs possibles. La classe hérite de `\Test` pour pouvoir appeler
 * `assertTrue()`, protégée, sur cet appelant.
 *
 * Qui lance node par cette aide se retrouve par `git grep -n "NodeTest::run("`.
 */
abstract class NodeTest extends \Test {

	// En octets, ce que le message d'échec cite de chaque sortie de node : son début, puis sa fin, où node écrit
	// l'exception qui l'arrête
	const QUOTE_START = 3000;
	const QUOTE_END = 1000;

	// En secondes, ce que node a pour finir : figé, il retiendrait sinon la passe entière et les verrous que le test tient dans
	// la base
	const TIMEOUT = 300;

	// bash met node dans un groupe de processus à lui (`set -m`), ce que PHP ne sait pas faire, et arrête ce groupe en sortant :
	// node fini, délai passé, ou passe interrompue par Ctrl+C ou `timeout`, dont bash reçoit le signal avec elle. PHP mort sans que
	// bash le sache (`kill -9`, de PHP seul ou de tout son groupe, Ctrl+\), une garde arrête node : d'un groupe à elle aussi, elle
	// lit un tuyau où rien ne s'écrit et dont PHP tient seul l'autre bout, que le système ferme avec PHP. bash l'arrête en sortant,
	// par `$!`, qui nomme le dernier processus lancé : un signal reçu avant qu'elle parte y trouve node. Il sort sans attendre leur
	// fin : un `wait` dans ce piège tourne sans fin sous bash 5.3 quand la garde finit au même instant, ce qu'elle fait au délai.
	// Survit un processus que node détache, qui change de groupe. Node lancé, bash se tait (`exec`) : celui de macOS écrirait la fin
	// de node parmi ses erreurs. bash garde la sortie standard, qui ne finit donc qu'avec lui, même quand node ferme la sienne
	const LAUNCHER = 'set -m; trap \'kill -KILL -- -$node -$!\' EXIT; node "$@" 3<&- & node=$!; { read -r; kill -KILL -- -$node; } <&3 >/dev/null 2>&1 & exec 2>/dev/null; wait $node';

	// Le code que bash rend quand la commande n'existe pas
	const CODE_ABSENT = 127;

	/**
	 * Lance node sur `$script`, passé sur l'entrée standard, et rend ce qu'il écrit en JSON sur la
	 * sortie standard.
	 *
	 * @param string $purpose Ce que le test éprouve, pour le message qui dit que node manque (« ce test éprouve les brouettes du bourg »)
	 * @param array $arguments Les arguments de node, `-` lisant le script sur l'entrée standard
	 * @param array $environment Les variables d'environnement à ajouter à `PATH`, rappelées par le message d'échec
	 * @param int $timeout En secondes, ce que node a pour finir avant d'être arrêté et compté en échec ; un calcul qui dure plus passe le sien
	 */
	public static function run(\Test $test, string $script, string $purpose, array $arguments = ['-'], array $environment = [], int $timeout = self::TIMEOUT): array {

		// Des fichiers et non des tuyaux, pour le script et pour les erreurs : un tuyau plein (64 Ko) arrête celui qui y écrit
		// tant que l'autre ne lit pas
		$input = tmpfile();
		fwrite($input, $script);
		rewind($input);

		$file = tmpfile();

		$process = proc_open(['bash', '-c', self::LAUNCHER, 'bash', ...$arguments], [0 => $input, 1 => ['pipe', 'w'], 2 => $file, 3 => ['pipe', 'r']], $pipes, NULL, ['PATH' => getenv('PATH')] + $environment);

		if(is_resource($process) === FALSE) {
			$test->assertTrue(FALSE, 'bash ne se lance pas ici : '.$purpose.' sous node, que bash lance, l\'installer sur la machine qui lance les tests');
			return [];
		}

		stream_set_blocking($pipes[1], FALSE);

		$deadline = hrtime(TRUE) + $timeout * 1000000000;
		$output = '';

		while(feof($pipes[1]) === FALSE and hrtime(TRUE) < $deadline) {

			$read = [$pipes[1]];
			$write = NULL;
			$except = NULL;

			if(stream_select($read, $write, $except, 0, 100000) > 0) {
				$output .= fread($pipes[1], 65536);
			}

		}

		$finished = feof($pipes[1]);

		if($finished === FALSE) {
			proc_terminate($process);
		}

		fclose($pipes[1]);
		fclose($input);

		$code = proc_close($process);

		rewind($file);
		$errors = stream_get_contents($file);
		fclose($file);

		$variables = array_map(fn(string $name, string $value) => $name.'='.$value, array_keys($environment), $environment);
		$context = ($variables === [] ? '' : ' ('.implode(', ', $variables).')').' : '.self::quote($output, 'de sortie').self::quote($errors, 'd\'erreurs');

		// Un script qui sort par ce code se lit dans ce que le message cite
		if($test->assertTrue($code !== self::CODE_ABSENT, 'node ne se lance pas ici : '.$purpose.' sous node, l\'installer sur la machine qui lance les tests'.$context) === FALSE) {
			return [];
		}

		if($finished === FALSE) {
			$test->assertTrue(FALSE, 'node rend la main en '.$timeout.' s, délai qu\'un poste chargé peut atteindre'.$context);
			return [];
		}

		$result = json_decode($output, TRUE);

		$test->assertTrue(is_array($result), 'node rend son résultat'.$context);

		// Un scalaire JSON n'est pas un résultat : l'échec est déjà compté, l'appelant lit un tableau vide.
		return is_array($result) ? $result : [];

	}

	/**
	 * Ce que le message d'échec cite de `$text`, écrit par node : tout, ou son début et sa fin autour du compte de ses octets.
	 *
	 * @param string $kind Ce que sont ces octets, dans ce compte (« d'erreurs »)
	 */
	private static function quote(string $text, string $kind): string {

		if(strlen($text) > self::QUOTE_START + self::QUOTE_END) {
			$text = mb_strcut($text, 0, self::QUOTE_START).' […] '.strlen($text).' octets '.$kind.' en tout […] '.mb_strcut($text, -self::QUOTE_END);
		}

		// Un node arrêté au milieu d'une lettre accentuée n'en écrit que le premier octet
		return mb_scrub($text);

	}

}
?>
