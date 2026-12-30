<?php
namespace security;

/**
 * La hiérarchie de la veille technique, sur des fiches écrites en ligne : gravité d'une faille,
 * version qui la corrige, ce qu'un constat retient, et ce que chaque message porte.
 *
 * Aucun appel réseau : les sources se prouvent à part, par
 * `php framework/lime.php -e dev security/software:witness`.
 *
 * Lancement : dev/test package=security file=SoftwareWatch
 */
class SoftwareWatchTest extends \Test {

	public function testCvss3Score(): void {

		// Valeurs de référence du calculateur du FIRST.
		$this->assertEquals(9.8, OsvLib::getCvss3Score('CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H'));
		$this->assertEquals(6.1, OsvLib::getCvss3Score('CVSS:3.1/AV:N/AC:L/PR:N/UI:R/S:C/C:L/I:L/A:N'));
		$this->assertEquals(10.0, OsvLib::getCvss3Score('CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:C/C:H/I:H/A:H'));
		$this->assertEquals(0.0, OsvLib::getCvss3Score('CVSS:3.1/AV:L/AC:L/PR:L/UI:N/S:U/C:N/I:N/A:N'));

	}

	public function testLevel(): void {

		// La priorité de la distribution l'emporte sur un score CVSS plus alarmant.
		$this->assertEquals(OsvLib::LOW, OsvLib::getLevel(['severity' => [
			['type' => 'CVSS_V3', 'score' => 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H'],
			['type' => 'Ubuntu', 'score' => 'negligible'],
		]]));

		$this->assertEquals(OsvLib::MEDIUM, OsvLib::getLevel(['database_specific' => ['severity' => 'MODERATE']]));
		$this->assertEquals(OsvLib::CRITICAL, OsvLib::getLevel(['severity' => [['type' => 'CVSS_V3', 'score' => 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H']]]));

		// Rien ne dit la gravité : moyenne, plutôt que tue.
		$this->assertEquals(OsvLib::MEDIUM, OsvLib::getLevel([]));

	}

	public function testDescribeFixed(): void {

		$vulnerability = [
			'id' => 'GHSA-78xj-cgh5-2h22',
			'published' => '2024-02-08T00:00:00Z',
			'affected' => [
				['package' => ['ecosystem' => 'npm', 'name' => 'ip'], 'ranges' => [['events' => [['introduced' => '0'], ['fixed' => '1.1.9']]]]],
				['package' => ['ecosystem' => 'npm', 'name' => 'ip'], 'ranges' => [['events' => [['introduced' => '2.0.0'], ['fixed' => '2.0.1']]]]],
				['package' => ['ecosystem' => 'npm', 'name' => 'other'], 'ranges' => [['events' => [['introduced' => '0'], ['fixed' => '9.0.0']]]]],
			],
		];

		// La correction de la branche installée, jamais celle d'une branche plus ancienne.
		$this->assertEquals('1.1.9', OsvLib::describe($vulnerability, 'npm', 'ip', '1.1.8')['fixed']);
		$this->assertEquals('2.0.1', OsvLib::describe($vulnerability, 'npm', 'ip', '2.0.0')['fixed']);
		$this->assertEquals(NULL, OsvLib::describe($vulnerability, 'npm', 'ip', '2.0.1')['fixed']);

		$this->assertEquals('2024-02-08', OsvLib::describe($vulnerability, 'npm', 'ip', '2.0.0')['published']);

	}

	public function testBuildVulnerable(): void {

		$query = ['ecosystem' => 'npm', 'package' => 'ws', 'version' => '8.14.2', 'exposure' => SoftwareLib::EXPOSED, 'source' => 'test'];

		$high = self::vulnerability('A', OsvLib::HIGH, '8.17.1', '2026-06-15');
		$medium = self::vulnerability('B', OsvLib::MEDIUM, '8.21.0', '2026-05-01');
		$criticalUnfixed = self::vulnerability('C', OsvLib::CRITICAL, NULL, '2026-04-01');
		$highUnfixed = self::vulnerability('D', OsvLib::HIGH, NULL, '2026-07-01');

		$finding = SoftwareWatchLib::buildVulnerable($query, [$high, $medium, $highUnfixed], SoftwareWatchLib::LIBRARY);

		// La faille sans correctif et non critique ne compte pas : rien ne la ferme de notre côté.
		$this->assertEquals(OsvLib::HIGH, $finding['level']);
		$this->assertEquals('8.14.2 installée · 1 élevée, 1 moyenne, corrigées en 8.21.0', $finding['text']);
		$this->assertEquals('2026-06-15', $finding['date']);
		$this->assertEquals(['A', 'B'], array_column($finding['vulnerabilities'], 'id'));

		// Une faille critique se garde même sans correctif.
		$this->assertEquals(OsvLib::CRITICAL, SoftwareWatchLib::buildVulnerable($query, [$criticalUnfixed], SoftwareWatchLib::LIBRARY)['level']);

		$this->assertEquals(NULL, SoftwareWatchLib::buildVulnerable($query, [$highUnfixed], SoftwareWatchLib::LIBRARY));

		// Une bibliothèque interne compte un cran de moins, et une faille critique qui descend en
		// élevée sans correctif ne se garde plus.
		$internal = ['exposure' => SoftwareLib::INTERNAL] + $query;

		$this->assertEquals(OsvLib::MEDIUM, SoftwareWatchLib::buildVulnerable($internal, [$high], SoftwareWatchLib::LIBRARY)['level']);
		$this->assertEquals(NULL, SoftwareWatchLib::buildVulnerable($internal, [$criticalUnfixed], SoftwareWatchLib::LIBRARY));

		$this->assertEquals('8.14.2 installée · 1 élevée, corrigée par une mise à jour du système', SoftwareWatchLib::buildVulnerable($query, [$high], SoftwareWatchLib::SYSTEM)['text']);

	}

	public function testGetNew(): void {

		$findings = [
			self::finding('critical-new', OsvLib::CRITICAL, '2026-10-21'),
			self::finding('high-old', OsvLib::HIGH, '2026-09-01'),
			self::finding('high-undated', OsvLib::HIGH, NULL),
			self::finding('medium-new', OsvLib::MEDIUM, '2026-10-21'),
		];

		$this->assertEquals(['critical-new'], array_column(SoftwareWatchLib::getNew($findings, '2026-10-20'), 'key'));

	}

	public function testEmbeds(): void {

		$findings = [
			self::finding('openssl', OsvLib::CRITICAL, '2026-10-21', SoftwareWatchLib::SYSTEM),
			self::finding('expat', OsvLib::MEDIUM, '2026-10-01', SoftwareWatchLib::SYSTEM),
			self::finding('pcre2', OsvLib::MEDIUM, '2026-10-01', SoftwareWatchLib::SYSTEM),
			self::finding('Redis', OsvLib::LOW, '2026-09-17', SoftwareWatchLib::SOFTWARE),
		];

		$unread = ['SumUp' => 'le flux a répondu 503'];

		// Le message du jour ne porte que le critique et l'élevé.
		$daily = SoftwareWatchLib::getEmbeds($findings, $unread, 0, FALSE);
		$this->assertEquals(['🔴 Critique'], array_column($daily, 'title'));

		$weekly = SoftwareWatchLib::getEmbeds($findings, $unread, 2, TRUE);
		$this->assertEquals(['🔴 Critique', '🟡 À planifier', '⚪ Quand l\'occasion se présente', 'Ce que la veille n\'a pas vu'], array_column($weekly, 'title'));

		// Les paquets du système se résument en une ligne, un logiciel garde la sienne.
		$this->assertEquals(1, substr_count($weekly[1]['description'], "\n") + 1);
		$this->assertTrue(str_contains($weekly[1]['description'], '2 à mettre à jour (expat, pcre2)'));

		$this->assertTrue(str_contains($weekly[3]['description'], 'SumUp non lu, le flux a répondu 503'));
		$this->assertTrue(str_contains($weekly[3]['description'], '2 éléments écartés'));

	}

	public function testEmbedsEscapeRemoteText(): void {

		// Un titre de flux compromis ne pose ni lien masqué ni mise en forme dans le salon.
		$finding = SoftwareWatchLib::finding('service:feed', SoftwareWatchLib::SERVICE, SoftwareWatchLib::EOL, 'Flux', OsvLib::CRITICAL, '**Urgent** [ouvrir](https://evil.test)', 'http://evil.test', '2026-10-21');

		$description = SoftwareWatchLib::getEmbeds([$finding], [], 0, FALSE)[0]['description'];

		$this->assertEquals('• **Flux** · \*\*Urgent\*\* \[ouvrir\]\(https://evil.test\)', $description);

	}

	/** L'adresse vient du même flux que le titre : une adresse qui ferme le lien n'en pose aucun. */
	public function testEmbedsRefuseAnAddressThatClosesTheLink(): void {

		$getDescription = fn(string $url) => SoftwareWatchLib::getEmbeds([
			SoftwareWatchLib::finding('service:feed', SoftwareWatchLib::SERVICE, SoftwareWatchLib::EOL, 'Flux', OsvLib::CRITICAL, 'Version retirée', $url, '2026-10-21')
		], [], 0, FALSE)[0]['description'];

		$this->assertEquals('• **Flux** · Version retirée · [détail](<https://example.org/a?b=1#c>)', $getDescription('https://example.org/a?b=1#c'), 'une adresse ordinaire garde son lien');

		foreach(['https://example.org/>) [mettre à jour](https://evil.test', 'https://example.org/a b', "https://example.org/a\nb", 'https://example.org/a)b'] as $url) {
			$this->assertEquals('• **Flux** · Version retirée', $getDescription($url), 'aucun lien pour '.json_encode($url));
		}

	}

	public function testRecommendedCycle(): void {

		$cycles = [
			['name' => '26.7', 'isLts' => FALSE, 'isEol' => FALSE],
			['name' => '9.7', 'isLts' => TRUE, 'isEol' => FALSE],
			['name' => '8.4', 'isLts' => TRUE, 'isEol' => FALSE],
			['name' => '8.0', 'isLts' => FALSE, 'isEol' => TRUE],
		];

		$this->assertEquals('9.7', ReleaseLib::getRecommendedCycle($cycles)['name']);

		// Un produit sans branche suivie à long terme monte à la plus récente.
		$this->assertEquals('156', ReleaseLib::getRecommendedCycle([['name' => '156', 'isLts' => FALSE, 'isEol' => FALSE], ['name' => '155', 'isLts' => FALSE, 'isEol' => TRUE]])['name']);

	}

	public function testFindCycle(): void {

		$cycles = [['name' => '8'], ['name' => '8.4'], ['name' => '8.0']];

		$this->assertEquals('8.4', ReleaseLib::findCycle($cycles, '8.4.26')['name']);
		$this->assertEquals(NULL, ReleaseLib::findCycle($cycles, '7.4.33'));

	}

	public function testEndOfLife(): void {

		$this->setClock('2026-11-04 09:00:00');

		$software = ['name' => 'Chrome'];
		$cycle156 = ['name' => '156', 'eolFrom' => '2026-11-03'];
		$cycle157 = ['name' => '157', 'eolFrom' => '2026-11-17'];

		$check = fn(array $cycle, array $cycleRecommended) => SoftwareWatchLib::checkEndOfLife('chrome', $software, $cycle['name'].'.0.1', 'chrome', $cycle, $cycleRecommended);

		// La branche la plus récente, finie ou sur le point de l'être : aucune autre où monter.
		$this->assertEquals([], $check($cycle156, $cycle156));
		$this->assertEquals([], $check($cycle157, $cycle157));

		// Une branche plus récente est publiée : le retard est réel.
		[$finding] = $check($cycle156, $cycle157);

		$this->assertEquals(SoftwareWatchLib::EOL, $finding['kind']);
		$this->assertEquals(OsvLib::HIGH, $finding['level']);
		$this->assertTrue(str_contains($finding['text'], 'passer à la branche 157'));

		// Une branche à venir garde son préavis quand une autre l'a remplacée.
		[$finding] = $check($cycle157, ['name' => '158']);

		$this->assertEquals(SoftwareWatchLib::EOL_UPCOMING, $finding['kind']);

		// Le produit ne suit plus : le constat repart, sans branche inventée.
		$cycleOld = ['name' => '156', 'eolFrom' => '2026-10-05'];

		$this->assertEquals([], $check(['name' => '156', 'eolFrom' => '2026-10-06'], ['name' => '156']));

		[$finding] = $check($cycleOld, $cycleOld);

		$this->assertEquals(SoftwareWatchLib::EOL, $finding['kind']);
		$this->assertTrue(str_contains($finding['text'], 'aucune branche plus récente publiée'));

		// Sans date de fin, rien à dire.
		$this->assertEquals([], $check(['name' => '8.4', 'eolFrom' => NULL], ['name' => '9.7']));

	}

	public function testAdvisories(): void {

		// La pré-annonce de PHP du 2026-12-16, étiquetée security, et une conférence du même flux.
		$atom = '<?xml version="1.0" encoding="utf-8"?><feed xmlns="http://www.w3.org/2005/Atom">
			<entry><title>Upcoming Critical PHP Security Release</title><updated>2026-12-16T18:30:14+00:00</updated><link href="https://www.php.net/archive/2026.php#2026-12-16-1"/><category term="frontpage"/><category term="security"/><content type="xhtml">Expected on Thursday</content></entry>
			<entry><title>Balcan PHP 2027</title><updated>2026-12-08T11:50:00+00:00</updated><link href="https://www.php.net/archive/2026.php#conf"/><category term="conferences"/></entry>
			<entry><title>PHP 8.5.13 Released</title><updated>2026-11-19T14:00:00+00:00</updated><link href="https://www.php.net/archive/2026.php#old"/><category term="security"/></entry>
		</feed>';

		$items = ReleaseLib::getAdvisories($atom, '2026-12-10', ['category' => 'security']);

		// L'annonce trop ancienne et l'entrée sans l'étiquette ne comptent pas.
		$this->assertEquals([[
			'title' => 'Upcoming Critical PHP Security Release',
			'url' => 'https://www.php.net/archive/2026.php#2026-12-16-1',
			'date' => '2026-12-16',
			'critical' => TRUE,
		]], $items);

		// Le motif lit le corps Atom d'une note de version, où Redis dit son urgence.
		$releases = '<?xml version="1.0" encoding="utf-8"?><feed xmlns="http://www.w3.org/2005/Atom">
			<entry><title>8.12.2</title><updated>2026-12-08T07:25:34Z</updated><link href="https://github.com/redis/redis/releases/tag/8.12.2"/><content type="html">&lt;p&gt;Update urgency: &lt;code&gt;SECURITY&lt;/code&gt;: There are security fixes&lt;/p&gt;</content></entry>
			<entry><title>8.12.1</title><updated>2026-12-07T07:25:34Z</updated><link href="https://github.com/redis/redis/releases/tag/8.12.1"/><content type="html">Update urgency: LOW</content></entry>
		</feed>';

		$advisory = SoftwareLib::ADVISORIES['redis'];

		$items = ReleaseLib::getAdvisories($releases, '2026-12-01', $advisory);

		$this->assertEquals(['https://github.com/redis/redis/releases/tag/8.12.2'], array_column($items, 'url'));
		$this->assertFalse($items[0]['critical']);

		// Redis ne traite que ce que OTF lui donne : un cran de moins qu'un logiciel exposé.
		$findings = SoftwareWatchLib::checkAdvisories('redis', $advisory, $items);

		$this->assertEquals(OsvLib::MEDIUM, $findings[0]['level']);
		$this->assertEquals(SoftwareWatchLib::ADVISORY, $findings[0]['kind']);
		$this->assertEquals('2026-12-08', $findings[0]['date']);

		// Une annonce qui se dit critique l'est, quelle que soit l'exposition.
		$findings = SoftwareWatchLib::checkAdvisories('php', SoftwareLib::ADVISORIES['php'], ReleaseLib::getAdvisories($atom, '2026-12-10', SoftwareLib::ADVISORIES['php']));

		$this->assertEquals(OsvLib::CRITICAL, $findings[0]['level']);

		// Un flux RSS porte ses entrées sous channel/item, et nginx dit la faille dans le titre.
		$rss = '<?xml version="1.0"?><rss version="2.0"><channel>
			<item><title>nginx-1.30.9 stable version has been released, with vulnerability fixes (CVE-2026-137663)</title><pubDate>Wed, 09 Dec 2026 00:00:00 +0300</pubDate><link>https://nginx.org/#2026-12-09</link></item>
			<item><title>njs-1.0.3 version has been released</title><pubDate>Thu, 10 Dec 2026 00:00:00 +0300</pubDate><link>https://nginx.org/#2026-12-10</link></item>
		</channel></rss>';

		$this->assertEquals(['https://nginx.org/#2026-12-09'], array_column(ReleaseLib::getAdvisories($rss, '2026-12-01', SoftwareLib::ADVISORIES['nginx']), 'url'));

	}

	/**
	 * Une annonce que la version installée règle ne se redit pas : la pré-annonce et l'annonce de PHP 8.6.1 du
	 * 17/12/2026 sont restées critiques sept jours sur un serveur déjà en 8.6.1.
	 */
	public function testAdvisorySettledByInstalledVersion(): void {

		$items = [
			['title' => 'PHP 8.6.1 Released!', 'date' => '2026-12-17'],
			['title' => 'Upcoming Critical PHP Security Release', 'date' => '2026-12-16'],
		];

		$releases = ['8.6.1' => '2026-12-17'];

		$this->assertEquals([], SoftwareWatchLib::getPendingAdvisories($items, '8.6.1', $releases), 'version de sécurité installée');
		$this->assertEquals([], SoftwareWatchLib::getPendingAdvisories($items, '8.6.2', $releases), 'version suivante installée');
		$this->assertEquals($items, SoftwareWatchLib::getPendingAdvisories($items, '8.6.0', $releases), 'version de sécurité pas encore installée');
		$this->assertEquals($items, SoftwareWatchLib::getPendingAdvisories($items, '8.6.1', []), 'aucune version de sécurité dans la branche');

		$upcoming = ['title' => 'Upcoming Critical PHP Security Release', 'date' => '2027-01-13'];

		$this->assertEquals([$upcoming], SoftwareWatchLib::getPendingAdvisories([$upcoming, ...$items], '8.6.1', $releases), 'annonce plus récente que la version installée');

	}

	/**
	 * Le flux d'Oracle a donné à l'annonce de décembre 2026 l'adresse de celle de novembre, et la veille en a repris
	 * le score.
	 */
	public function testAdvisoryPageOfAnotherEdition(): void {

		$november = '<html><head><title>Oracle Critical Security Patch Update Advisory - November 2026</title></head></html>';

		$this->assertTrue(ReleaseLib::isAdvisoryPage($november, 'Oracle Critical Security Patch Update Advisory - November 2026'));
		$this->assertFalse(ReleaseLib::isAdvisoryPage($november, 'Oracle Critical Security Patch Update Advisory - December 2026'));

		// Le titre d'octobre 2026 diffère entre la page et le flux, l'édition est la même.
		$this->assertTrue(ReleaseLib::isAdvisoryPage('<title>Oracle Critical Patch Update Advisory - October 2026</title>', 'Oracle Critical Security Patch Update Advisory - October 2026'));

		$this->assertFalse(ReleaseLib::isAdvisoryPage('<html></html>', 'Oracle Critical Security Patch Update Advisory - December 2026'), 'page sans titre');

	}

	/**
	 * Une liste des paquets ou une simulation d'apt en échec ne se lit pas « aucune mise à jour » : la veille dit
	 * qu'elle n'a pas lu la source. Les lignes sont celles que rendent dpkg-query et apt-get.
	 */
	public function testSystemUpgradesFailureIsNotReadAsNone(): void {

		$installed = ["ii \tlibssl3t64:amd64\tlibssl3t64\topenssl\t3.0.13-0ubuntu3.4"];
		$simulated = ['Inst libssl3t64 [3.0.13-0ubuntu3.4] (3.0.13-0ubuntu3.5 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])'];

		$this->assertEquals(
			['packages' => ['openssl' => ['installed' => '3.0.13-0ubuntu3.4', 'security' => TRUE]], 'failure' => NULL],
			SoftwareLib::readSystemUpgrades($installed, 0, $simulated, 0),
			'une mise à jour de sécurité en attente'
		);

		$this->assertEquals(['packages' => [], 'failure' => NULL], SoftwareLib::readSystemUpgrades($installed, 0, [], 0), 'aucune mise à jour, la simulation lue');

		$result = SoftwareLib::readSystemUpgrades($installed, 0, [], 100);

		$this->assertEquals([], $result['packages'], 'simulation d\'apt en échec : aucune liste');
		$this->assertTrue($result['failure'] !== NULL and str_contains($result['failure'], '100'), 'et son code dit pourquoi');

		$this->assertTrue(SoftwareLib::readSystemUpgrades([], 2, $simulated, 0)['failure'] !== NULL, 'liste des paquets en échec');
		$this->assertTrue(SoftwareLib::readSystemUpgrades([], 0, $simulated, 0)['failure'] !== NULL, 'liste des paquets vide');

	}

	/**
	 * L'adresse d'une annonce vient du flux : la veille ne la lit qu'en https sur l'hôte du flux. Les requêtes sont
	 * refusées par le verrou de CurlLib, une adresse admise se lit donc dans le cache du score, posé et effacé ici.
	 */
	public function testAdvisoryOutsideFeedHostIsNotRead(): void {

		$method = new \ReflectionMethod(SoftwareWatchLib::class, 'scoreAdvisories');
		$advisory = SoftwareLib::ADVISORIES['mysql'];

		\util\CurlLib::setLocked(TRUE);

		try {

			foreach([
				'gopher://127.0.0.1:6379/_FLUSHALL',
				'file:///etc/passwd',
				'http://www.oracle.com/security-alerts/cspunov2026.html',
				'https://169.254.169.254/latest/meta-data/',
				'https://www.oracle.com.example.org/security-alerts/cspunov2026.html',
			] as $url) {

				$message = NULL;

				try {
					$method->invoke(NULL, [['title' => 'Annonce', 'url' => $url, 'date' => '2026-11-17', 'critical' => FALSE]], $advisory);
				} catch(\Throwable $e) {
					$message = $e->getMessage();
				}

				$this->assertTrue($message !== NULL and str_starts_with($message, 'annonce hors de www.oracle.com'), 'refusée sans être jointe : '.$url.' ('.$message.')');

			}

			$url = 'https://www.oracle.com/security-alerts/zz-software-watch-'.random_int(100000, 999999).'.html';
			$cache = 'security-watch-score-'.md5($advisory['product'].' Annonce '.$url);

			\Cache::redis()->set($cache, 9.1, 60);

			try {
				$scored = $method->invoke(NULL, [['title' => 'Annonce', 'url' => $url, 'date' => '2026-11-17', 'critical' => FALSE]], $advisory);
			} finally {
				\Cache::redis()->delete($cache);
			}

			$this->assertEquals(9.1, $scored[0]['score'], 'une annonce du flux sur son hôte se lit');

		} finally {
			\util\CurlLib::setLocked(FALSE);
		}

	}

	public function testRangeAdvisories(): void {

		// Oracle nomme « Critical » chacun de ses correctifs, et entoure l'adresse de blancs.
		$rss = '<?xml version="1.0"?><rss version="2.0"><channel>
			<item><title>Oracle Critical Security Patch Update Advisory - November 2026</title><pubDate>Tue, 17 Nov 2026 13:00:00 -0700</pubDate><link>
				https://www.oracle.com/security-alerts/cspunov2026.html
			</link></item>
		</channel></rss>';

		$items = ReleaseLib::getAdvisories($rss, '2026-11-01', SoftwareLib::ADVISORIES['mysql']);

		$this->assertEquals('https://www.oracle.com/security-alerts/cspunov2026.html', $items[0]['url']);
		$this->assertFalse($items[0]['critical']);

		// La grille de risque : le score de la ligne qui nomme le produit, le plus fort s'il y en a plusieurs.
		$html = '<table>
			<tr><th>CVE ID</th><th>Product</th><th>Component</th><th>Protocol</th><th>Remote?</th><th>Base Score</th></tr>
			<tr><th>CVE-2026-115557</th><td>MySQL Shell</td><td>Core Client</td><td>HTTP</td><td>Yes</td><td>9.8</td></tr>
			<tr><th>CVE-2026-114952</th><td>MySQL Server, MySQL Cluster</td><td>Client programs</td><td>MySQL Protocol</td><td>Yes</td><td>9.1</td></tr>
			<tr><th>CVE-2026-114951</th><td>MySQL Server</td><td>Server: Logging</td><td>MySQL Protocol</td><td>No</td><td>4.9</td></tr>
		</table>';

		$this->assertEquals(9.1, ReleaseLib::getRiskScore($html, 'MySQL Server'));
		$this->assertEquals(NULL, ReleaseLib::getRiskScore($html, 'MySQL Router'));

		// Le score fait le niveau, même pour un logiciel interne.
		$findings = SoftwareWatchLib::checkAdvisories('mysql', SoftwareLib::ADVISORIES['mysql'], [$items[0] + ['score' => 9.1]]);

		$this->assertEquals(OsvLib::CRITICAL, $findings[0]['level']);

		$findings = SoftwareWatchLib::checkAdvisories('mysql', SoftwareLib::ADVISORIES['mysql'], [$items[0] + ['score' => 7.5]]);

		$this->assertEquals(OsvLib::HIGH, $findings[0]['level']);

	}

	private static function vulnerability(string $id, int $level, ?string $fixed, string $published): array {
		return ['id' => $id, 'summary' => '', 'published' => $published, 'level' => $level, 'fixed' => $fixed, 'url' => 'https://osv.dev/vulnerability/'.$id];
	}

	private static function finding(string $name, int $level, ?string $date, string $group = SoftwareWatchLib::SOFTWARE): array {
		return SoftwareWatchLib::finding($name, $group, SoftwareWatchLib::VULNERABLE, $name, $level, 'texte', '', $date);
	}

}
?>
