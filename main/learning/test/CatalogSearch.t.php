<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * La recherche du catalogue public, par titre, lieu et réseau, et son filtre « Où » : ce qu'elle trouve
 * dans chacun des deux onglets, ce qu'elle ne sort jamais, et l'adresse qui la garde. Puis où mène une
 * ligne de l'onglet Prochaines dates.
 *
 * L'horloge est figée en octobre 2035, où aucune date de la base de dev n'est à venir. Les formations du
 * décor portent des mots qu'aucune autre n'a : la recherche ne rend qu'elles.
 *
 * Lancement : dev/test package=learning file=CatalogSearch
 */
class CatalogSearchTest extends LearningDateFixtureTest {

	const NOW = '2035-10-05 12:00:00';

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

	}

	/**
	 * Le titre se cherche sans casse ni accent, mot par mot, dans n'importe quel ordre, et le nom du
	 * réseau aussi.
	 */
	public function testNames(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createNamed('zzBineuse réglée au carré', Course::ACCEPTED, Course::REMOTE);
		$eCourseOther = $this->createNamed('zzBineuse guidée', Course::ACCEPTED, Course::ONLINE);

		$this->assertEquals([$eCourse['id'], $eCourseOther['id']], $this->search('zzbineuse'), 'un mot du titre');
		$this->assertEquals([$eCourse['id']], $this->search('  REGLEE   zzbineuse '), 'deux mots, sans casse, sans accent et dans le désordre');
		$this->assertEquals([], $this->search('zzbineuse zzabsent'), 'un mot de trop n\'en rend aucune');

		$found = $this->search('zzbineuse '.$this->eStructureNetwork['name']);
		$this->assertEquals([$eCourse['id'], $eCourseOther['id']], $found, 'le nom du réseau, à côté du titre');

	}

	/**
	 * Une formation que le catalogue ne montre pas ne se trouve pas davantage.
	 */
	public function testCatalogOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createNamed('zzHerse acceptée', Course::ACCEPTED, Course::REMOTE);

		$this->createNamed('zzHerse brouillon', Course::ACCEPTED, Course::REMOTE, Course::DRAFT);
		$this->createNamed('zzHerse refusée', Course::REFUSED, Course::REMOTE);
		$this->createNamed('zzHerse proposée', Course::PROPOSED, Course::REMOTE);
		$this->createNamed('zzHerse privée', Course::PRIVATE, Course::REMOTE);

		$this->assertEquals([$eCourse['id']], $this->search('zzherse'), 'la seule acceptée et publiée, ni brouillon, ni refusée, ni proposée, ni privée');

	}

	/**
	 * Le lieu se cherche sur chaque date : l'agenda ne garde que celles de ce lieu, et la formation
	 * parait dans l'autre onglet dès qu'une de ses dates y est.
	 */
	public function testPlace(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createNamed('zzSemis en plein champ', Course::ACCEPTED, Course::ONSITE);
		$eCourseOther = $this->createNamed('zzSemis sous abri', Course::ACCEPTED, Course::ONSITE);

		$eDateLyon = $this->createPlaced($eCourse, 15, 'Halle zzTony, Lyon');
		$this->createPlaced($eCourse, 20, 'Salle zzNord, Paris');
		$this->createPlaced($eCourseOther, 25, 'Salle zzNord, Paris');

		$this->assertEquals([[$eCourse['id']], [$eDateLyon['id']]], [$this->search('lyon zztony'), $this->searchDates('lyon zztony')], 'la formation et sa seule date de Lyon');
		$this->assertEquals([[$eCourse['id'], $eCourseOther['id']], 2], [$this->search('zznord'), count($this->searchDates('zznord'))], 'les deux formations de Paris, une date chacune');
		$this->assertEquals([[$eCourse['id']], 1], [$this->search('champ paris'), count($this->searchDates('champ paris'))], 'un mot dans le titre, l\'autre dans le lieu');
		$this->assertEquals([[], []], [$this->search('abri lyon'), $this->searchDates('abri lyon')], 'le titre de l\'une et le lieu de l\'autre ne se mêlent pas');

		$data = $this->executeView('formations', ['search' => 'zznord']);
		$this->assertEquals([2, 2], [$data->courses, $data->dates], 'les compteurs des deux onglets suivent la recherche');

	}

	/**
	 * « Où » : une formation mixte se tient en présentiel et en visio, une date selon ses séances, et une
	 * formation en ligne n'a pas de date.
	 */
	public function testWhere(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$courses = [];
		$dates = [];

		foreach([Course::ONSITE, Course::REMOTE, Course::ONLINE] as $index => $type) {

			$eCourse = $this->createNamed('zzPaillage '.$type, Course::ACCEPTED, $type);
			$courses[$type] = $eCourse['id'];

			if($type !== Course::ONLINE) {
				$dates[$type] = $this->createDate($eCourse, 12 + $index)['id'];
			}

		}

		// Une formation devient mixte par ses dates, l'une en présentiel et l'autre en visio.
		$eCourse = $this->createNamed('zzPaillage mixte', Course::ACCEPTED, Course::ONSITE);
		$courses[Course::MIXED] = $eCourse['id'];

		$dateOnsite = $this->createDate($eCourse, 15)['id'];

		$eDateRemote = $this->createDate($eCourse, 16);
		$eDateRemote['cDateSequence']->first()->merge(['mode' => DateSequence::REMOTE, 'place' => NULL]);
		DateLib::update($eDateRemote, ['sequences']);

		$this->assertEquals(Course::MIXED, $this->getCourse($eCourse['id'])['type'], 'décor : la formation est mixte');

		$this->assertEquals(array_values($courses), $this->search('zzpaillage'), 'partout, les quatre');
		$this->assertEquals([$courses[Course::ONSITE], $courses[Course::MIXED]], $this->search('zzpaillage', ['type' => Course::ONSITE]), 'en présentiel, la mixte comprise');
		$this->assertEquals([$courses[Course::REMOTE], $courses[Course::MIXED]], $this->search('zzpaillage', ['type' => Course::REMOTE]), 'en visio, la mixte comprise');
		$this->assertEquals([$courses[Course::ONLINE]], $this->search('zzpaillage', ['type' => Course::ONLINE]), 'en ligne');

		$this->assertEquals([$dates[Course::ONSITE], $dateOnsite], $this->searchDates('zzpaillage', ['type' => Course::ONSITE]), 'les dates en présentiel, celle de la mixte comprise');
		$this->assertEquals([$dates[Course::REMOTE], $eDateRemote['id']], $this->searchDates('zzpaillage', ['type' => Course::REMOTE]), 'les dates en visio, celle de la mixte comprise');
		$this->assertEquals([], $this->searchDates('zzpaillage', ['type' => Course::ONLINE]), 'aucune en ligne');

		$this->assertEquals(array_values($courses), $this->search('zzpaillage', ['type' => 'zzabsent']), 'un mode que le filtre ne propose pas est ignoré');

		$this->setClock('2036-01-10 12:00:00');

		$this->assertEquals([[$courses[Course::ONSITE], $courses[Course::MIXED]], [$courses[Course::REMOTE], $courses[Course::MIXED]]], [$this->search('zzpaillage', ['type' => Course::ONSITE]), $this->search('zzpaillage', ['type' => Course::REMOTE])], 'ses dates passées, chaque formation garde son mode, et la mixte les deux');

	}

	/**
	 * L'adresse garde la recherche et les filtres d'un geste à l'autre : chaque onglet, chaque mode, et les
	 * deux formulaires, qui portent en champs cachés ce que l'autre a posé.
	 */
	public function testAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);
		$this->createDate($this->createNamed('zzArrosage & goutte', Course::ACCEPTED, Course::REMOTE), 12);

		$input = ['tab' => 'dates', 'search' => 'zzarrosage & "goutte"', 'type' => Course::REMOTE, 'theme' => (string)$this->eTheme['id'], 'level' => (string)$this->eLevel['id']];
		$dom = $this->renderCatalog($input);

		$this->assertEquals(array_diff_key($input, ['tab' => NULL]), $this->getQuery($dom, '//div[contains(@class, "tabs-item")]/a[1]'), 'l\'onglet Formations garde tout le reste');
		$this->assertEquals($input, $this->getQuery($dom, '//div[contains(@class, "tabs-item")]/a[2]'), 'l\'onglet Prochaines dates garde tout');

		$this->assertEquals(array_diff_key($input, ['search' => NULL]), $this->getHidden($dom, '//form[contains(@class, "learning-search-field")]'), 'la recherche garde les filtres');
		$this->assertEquals('zzarrosage & "goutte"', $dom->query('//form[contains(@class, "learning-search-field")]//input[@type="text"]')->item(0)->getAttribute('value'), 'et ce qui est cherché, échappé');
		$this->assertEquals(array_diff_key($input, ['theme' => NULL]), $this->getHidden($dom, '//form[contains(@class, "learning-filters")]'), 'les filtres gardent la recherche');

		$href = $dom->query('//div[@id="learning-catalog-search"]//a[contains(@href, "type='.Course::ONSITE.'")]')->item(0)?->getAttribute('href') ?? '';
		parse_str((string)parse_url($href, PHP_URL_QUERY), $query);
		$this->assertEquals(array_replace($input, ['type' => Course::ONSITE]), $query, 'un autre mode garde le reste');

	}

	/**
	 * Les filtres s'ouvrent quand l'un d'eux est posé, pas pour une recherche, qui se lit dans son champ.
	 */
	public function testFiltersOpen(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);
		$this->createNamed('zzRucher', Course::ACCEPTED, Course::ONLINE);

		$isOpen = fn(array $input): bool => $this->renderCatalog($input)->query('//div[@id="learning-catalog-search" and not(contains(@class, "hide"))]')->length === 1;

		$this->assertFalse($isOpen([]), 'repliés sans rien');
		$this->assertFalse($isOpen(['search' => 'zzrucher']), 'repliés sous une recherche');
		$this->assertTrue($isOpen(['type' => Course::ONLINE]), 'ouverts sous « Où »');
		$this->assertTrue($isOpen(['search' => 'zzrucher', 'level' => (string)$this->eLevel['id']]), 'et sous un niveau');

	}

	/**
	 * Le texte cherché est lu sur 100 caractères : chacun de ses mots se compare à chaque formation du catalogue.
	 */
	public function testLongText(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);
		$eCourse = $this->createNamed('zzVerger', Course::ACCEPTED, Course::ONLINE);

		$this->assertTrue(count($this->search('   ')) > 0, 'des espaces seuls rendent tout le catalogue');

		$text = str_pad('zzverger', 100, ' ').'zzabsent';
		$this->assertEquals([$eCourse['id']], $this->search($text), 'ce qui dépasse 100 caractères ne se cherche pas');
		$this->assertEquals(100, mb_strlen($this->executeView('formations', ['search' => str_repeat('é', 500)])->search->get('search')), 'ni ne revient dans le champ');

	}

	/**
	 * Une ligne de l'agenda mène à la page de sa date, où l'on s'inscrit, et dit son prix. Quand
	 * l'inscription se fait sur le site de l'organisme, elle mène à la fiche de la formation.
	 */
	public function testAgendaLink(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createNamed('zzTaille ouverte', Course::ACCEPTED, Course::REMOTE);
		$eDate = $this->createDate($eCourse, 12);
		$this->customizeDate($eDate, ['price' => 420.0, 'priceFunded' => NULL, 'funding' => NULL]);

		$eCourseExternal = $this->createNamed('zzTaille ailleurs', Course::ACCEPTED, Course::REMOTE);
		$this->createDate($eCourseExternal, 14);

		// Hors de `build()`, qui vérifierait que l'adresse est une page de la formation : le cas éprouve le lien.
		$eCourseExternal['externalOnly'] = TRUE;
		$eCourseExternal['externalUrl'] = 'https://formations.example.org/zztest';
		CourseLib::update($eCourseExternal, ['externalOnly', 'externalUrl']);

		$eCommunity = \structure\CommunityLib::getByStructure($this->eStructureNetwork);

		$links = [];
		$texts = [];

		foreach($this->renderCatalog(['tab' => 'dates', 'search' => 'zztaille'])->query('//a[contains(@class, "learning-date")]') as $node) {
			$links[] = $node->getAttribute('href');
			$texts[] = $node->textContent;
		}

		$this->assertEquals([DatePublicUi::urlDate($eCommunity, $eDate), CourseUi::url($eCourseExternal)], $links, 'la page de la date, puis la fiche');
		$this->assertTrue(str_contains($texts[0], '420'), 'le prix de la date sur sa ligne');

	}

	/**
	 * Une formation du réseau, sous son titre.
	 */
	private function createNamed(string $name, string $catalog, string $type, string $status = Course::PUBLISHED): Course {

		$eCourse = $this->createCourse($this->eStructureNetwork, $status, $catalog, type: $type);
		$eCourse['name'] = $name;

		CourseLib::update($eCourse, ['name']);

		return $this->getCourse($eCourse['id']);

	}

	/**
	 * Une date en présentiel, à ce lieu.
	 */
	private function createPlaced(Course $eCourse, int $offset, string $place): Date {

		$eDate = $this->createDate($eCourse, $offset);

		foreach($eDate['cDateSequence'] as $eDateSequence) {
			// Hors de `build()`, qui vérifierait que le lieu tient dans la colonne : le décor le choisit.
			DateSequence::model()->update($eDateSequence, ['place' => $place]);
		}

		return DateLib::getById($eDate['id']);

	}

	/**
	 * Les formations que l'onglet Formations montre, dans l'ordre de leur création.
	 *
	 * @return int[]
	 */
	private function search(string $search, array $input = []): array {

		$data = $this->executeView('formations', ['search' => $search] + $input);

		$courses = $data->cCourseFeatured->getIds();

		foreach($data->cThemeCatalog as $eTheme) {
			$courses = array_merge($courses, $eTheme['cCourse']->getIds());
		}

		sort($courses);

		return $courses;

	}

	/**
	 * Les dates que l'onglet Prochaines dates montre, dans leur ordre.
	 *
	 * @return int[]
	 */
	private function searchDates(string $search, array $input = []): array {

		$data = $this->executeView('formations', ['tab' => 'dates', 'search' => $search, 'all' => '1'] + $input);

		$this->assertEquals('dates', $data->tab, 'décor : l\'onglet des dates est ouvert');

		$dates = [];

		foreach($data->ccDateMonth as $cDate) {
			$dates = array_merge($dates, $cDate->getIds());
		}

		return $dates;

	}

	private function renderCatalog(array $input): \DOMXPath {

		$dom = new \DOMDocument();
		$dom->loadHTML('<?xml encoding="utf-8" ?>'.$this->renderRoute('formations', $input), LIBXML_NOERROR);

		return new \DOMXPath($dom);

	}

	private function getQuery(\DOMXPath $dom, string $path): array {

		$node = $dom->query($path)->item(0);

		if($this->assertTrue($node !== NULL, 'décor : le lien '.$path) === FALSE) {
			return [];
		}

		parse_str((string)parse_url($node->getAttribute('href'), PHP_URL_QUERY), $query);

		return $query;

	}

	private function getHidden(\DOMXPath $dom, string $form): array {

		$values = [];

		foreach($dom->query($form.'//input[@type="hidden"]') as $node) {
			$values[$node->getAttribute('name')] = $node->getAttribute('value');
		}

		return $values;

	}

}
?>
