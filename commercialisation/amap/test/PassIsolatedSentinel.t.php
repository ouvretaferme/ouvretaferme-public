<?php
namespace amap;

/**
 * Les tâches qui parcourent toutes les AMAP pour envoyer un rappel jouent chacune sous
 * `StructureLib::runInStructurePass()` : une erreur sur une AMAP se journalise, et les suivantes reçoivent
 * leurs e-mails. Dans une boucle nue, la première qui lève prive toutes les autres de rappel ce jour-là, sans
 * qu'aucun test du rappel le voie : ils jouent une AMAP à la fois.
 *
 * L'isolement lui-même est éprouvé dans `structure`. Ici se tient la forme de l'appel, parce qu'une passe
 * entière ne se joue pas en échec : elle écrirait à toutes les AMAP de la base de dev.
 *
 * Lancement : dev/test package=amap file=PassIsolatedSentinel
 */
class PassIsolatedSentinelTest extends \Test {

	/** Les boucles de passe, par Lib : une passe neuve se déclare ici, une passe retirée en sort. */
	const PASSES = [
		'commercialisation/amap/lib/ContractWaiting.l.php' => 1,
		'commercialisation/amap/lib/Duty.l.php' => 2,
		'commercialisation/amap/lib/Membership.l.php' => 1,
		'commercialisation/amap/lib/Remind.l.php' => 3
	];

	/** L'en-tête d'une boucle sur les réglages des AMAP, ou sur les contrats dont une offre vient d'échoir. */
	const LOOP = '/^\t+foreach\(\$(?:cConfiguration as \$eConfiguration|cContractExpired as \$eContract)\) \{\n(.*)$/m';

	const ISOLATED = '\structure\StructureLib::runInStructurePass(';

	public function testEveryPassIsolatesEachAmap(): void {

		$passes = [];
		$bare = [];

		foreach(\dev\SentinelLib::getFiles('.l.php') as $file => $path) {

			if(str_starts_with($file, 'commercialisation/amap/lib/') === FALSE) {
				continue;
			}

			if(preg_match_all(self::LOOP, file_get_contents($path), $matches) === 0) {
				continue;
			}

			$passes[$file] = count($matches[1]);

			foreach($matches[1] as $line) {
				if(str_starts_with(trim($line), self::ISOLATED) === FALSE) {
					$bare[] = $file.' : '.trim($line);
				}
			}

		}

		ksort($passes);

		$this->assertEquals([], $bare, 'une AMAP qui lève arrête la passe pour toutes les suivantes');
		$this->assertEquals(self::PASSES, $passes, 'les passes qui parcourent les AMAP ne sont plus celles déclarées dans PASSES');

	}

	/** Les gestes de minuit s'enchainent dans une même tâche : chacun a sa garde, sans quoi le premier qui lève prive la nuit des suivants. */
	public function testEveryMidnightGestureIsIsolated(): void {

		$content = file_get_contents(__DIR__.'/../page/cron/membership.p.php');
		$expire = substr($content, 0, strpos($content, "->cron('remind'"));

		$this->assertEquals(4, preg_match_all('/\\\\amap\\\\\w+Lib::\w+\(/', $expire), 'témoin : les gestes de minuit ne sont plus quatre');
		$this->assertEquals(4, preg_match_all('/^\t+\\\\structure\\\\StructureLib::runIsolated\(\'[^\']+\', fn\(\) => \\\\amap\\\\\w+Lib::\w+\(\)\);$/m', $expire), 'un geste de minuit se joue sans sa garde');

	}

}
