<?php
namespace dev;

/**
 * Un test ne pose pas de préfixe Redis à la main. `TransactionTest` donne à chaque méthode un cache vide, que les autres
 * passes et les pages de la dev ne lisent ni ne remplissent, et en efface les clés à la fin du processus.
 *
 * Un préfixe posé par-dessus défait cette isolation : `setPrefix()` remplace celui de la méthode, et `setPrefix('')`
 * rend le cache commun au reste de la méthode, où une valeur lue sous la transaction du test resterait après elle.
 *
 * La règle lit chaque fichier d'un dossier `test/`, décors compris. Le préfixe de chaque installation, que
 * `main/Lime.s.php` pose au démarrage, a la sienne (`main/main/test/RedisPrefixSentinel.t.php`).
 *
 * Ce qu'elle ne voit pas : un préfixe posé sur le client même par `setOption()`, par réflexion, sous un alias de
 * `RedisCache` ou depuis une classe qui en descend, et les fichiers de sentinelle.
 *
 * Lancement : dev/test package=dev file=TestCachePrefixSentinel
 */
class TestCachePrefixSentinelTest extends SentinelTest {

	const RULE = 'testCachePrefix';

	/**
	 * Les tests qui posent leur préfixe, avec leur raison, et le nombre d'appels.
	 */
	const DECLARED = [
		// Le texte d'un e-mail passe par le cache commun à la page que le générateur de PDF imprime, servie par un autre processus.
		'accounting/proof/test/EmailFixture.t.php' => 1,
		// Les rôles s'écrivent hors de toute transaction, sous laquelle `RoleLib::deferred()` ne remplit pas le cache : la classe descend de `\Test`.
		'base/structure/test/RoleCache.t.php' => 2,
		// Le décor ouvre et annule sa propre transaction sans descendre de `TransactionTest` : son préfixe part le jour où il en descend.
		'commercialisation/quotation/test/CommunityDecor.t.php' => 2,
		// L'agrégat des cultures se calcule la nuit et se lit vide s'il manque : celui de la dev se copie sous un préfixe connu avant que la méthode reçoive son cache vide.
		'community/exploration/test/Library.t.php' => 2,
		// Les tableaux de l'accueil s'écrivent à la main et rien ne s'écrit en base : la classe descend de `\Test`.
		'crop/plant/test/CommunityHome.t.php' => 4,
		// Éprouve `\RedisCache`, dont `flush()` refusé sous un préfixe, sur les cas de `CacheTest`, qui descend de `\Test`.
		'framework/dev/test/CacheRedis.t.php' => 2,
		// La base : elle pose le préfixe de chaque méthode, rend celui qu'elle a trouvé, et le retire pour effacer ses clés.
		'framework/dev/test/Transaction.t.php' => 3,
		// Éprouve le préfixe que donne la base, sous un cache « commun » à lui : celui de la dev n'est jamais écrit.
		'framework/dev/test/TransactionCache.t.php' => 5,
	];

	public function init(): void {

		foreach($this->getPhpTokens(['setPrefix']) as $file => $tokens) {

			if(str_contains($file, '/test/')) {
				$this->addFound(self::RULE, $file, self::find($tokens));
			}

		}

	}

	/**
	 * Les lignes des appels à `RedisCache::setPrefix()`.
	 *
	 * @return int[]
	 */
	public static function find(array $tokens): array {

		$lines = [];

		foreach($tokens as $index => [$type, $text, $line]) {

			if(
				$type === T_STRING and
				$text === 'setPrefix' and
				($tokens[$index - 1][0] ?? NULL) === T_DOUBLE_COLON and
				ltrim($tokens[$index - 2][1] ?? '', '\\') === 'RedisCache'
			) {
				$lines[] = $line;
			}

		}

		return $lines;

	}

	public function testNoPrefixIsSetByHand(): void {
		$this->assertRatchet(self::RULE, self::DECLARED, 'préfixe Redis posé à la main dans un test : faire descendre la classe de \dev\TransactionTest, qui donne à chaque méthode un cache vide et en efface les clés, puis retirer l\'appel et l\'effacement ; un test qui doit garder le sien se déclare avec sa raison');
	}

	public function testDetector(): void {

		$find = fn(string $code): array => self::find(SentinelLib::getTokens('<?php'."\n".$code));

		$this->assertEquals([2], $find('\RedisCache::setPrefix($this->getRedisPrefix());'), 'le nom complet');
		$this->assertEquals([2, 3], $find('RedisCache::setPrefix(\'test:\');'."\n".'RedisCache::setPrefix(\'\');'), 'le préfixe posé, puis rendu');
		$this->assertEquals([3], $find('\RedisCache'."\n".'::setPrefix(\'test:\');'), 'l\'appel à la ligne');

		$this->assertEquals([], $find('$prefix = \RedisCache::getPrefix();'), 'la lecture du préfixe');
		$this->assertEquals([], $find('\ModuleModel::setPrefix(NULL);'), 'une autre classe');
		$this->assertEquals([], $find('$this->setPrefix(\'test:\');'), 'une méthode du test');
		$this->assertEquals([], $find('// \RedisCache::setPrefix(\'test:\');'), 'un commentaire');
		$this->assertEquals([], $find('$code = \'\RedisCache::setPrefix(1);\';'), 'une chaine');

	}

}
?>
