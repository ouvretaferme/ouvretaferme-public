<?php
namespace selling;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les archives des ventes (`ArchiveUi::getList()`), au téléphone : la période de chacune et le bouton qui la télécharge, puis
 * son numéro, la date de sa création et son empreinte entière. Sur hier (`MainSetting::$archiveOpen`), elles se lisent
 * seulement.
 *
 * Les cas lisent ce que le téléphone montre, puis ce que le bureau montre (`PhoneFixture`). Le rendu se juge dans Chrome.
 * Les archives sont écrites à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=selling file=PhoneArchives
 */
class PhoneArchivesTest extends \Test {

	use \main\PhoneFixture;

	private bool $archiveOpenInitial;

	public function setUp(): void {
		$this->archiveOpenInitial = \main\MainSetting::$archiveOpen;
	}

	public function tearDown(): void {
		\main\MainSetting::$archiveOpen = $this->archiveOpenInitial;
	}

	public function testARowSaysItsPeriodAndDownloadsIt(): void {

		$document = $this->getPhoneDocument($this->getList());

		$this->assertEquals([['Période', 'Archive, date de création, SHA256']], array_map(
			fn(\Dom\Element $head) => array_map($this->getPhoneText(...), iterator_to_array($head->children)),
			iterator_to_array($document->querySelectorAll('thead > tr > th'))
		));

		$this->assertEquals([
			['12', '01/07/2025 au 31/12/2025', self::getSha256(12), '02/01/2026 à 14:05', 'Télécharger'],
			['11', '01/01/2025 au 30/06/2025', self::getSha256(11), '03/07/2025 à 08:30', 'Télécharger'],
		], $this->readCells($document));

		$this->assertEquals([['/selling/archives:get?id=12', TRUE, TRUE], ['/selling/archives:get?id=11', TRUE, TRUE]], $this->readDownloads($document), 'chaque rang télécharge la sienne, sans quitter la page');

	}

	/** Une archive d'hier ne se télécharge pas : son rang garde le reste, et la page mène à la production. */
	public function testYesterdayOnlyReadsThem(): void {

		\main\MainSetting::$archiveOpen = FALSE;

		$html = $this->getList();
		$document = $this->getPhoneDocument($html);

		$this->assertEquals([
			['12', '01/07/2025 au 31/12/2025', self::getSha256(12), '02/01/2026 à 14:05'],
			['11', '01/01/2025 au 30/06/2025', self::getSha256(11), '03/07/2025 à 08:30'],
		], $this->readCells($document));

		$this->assertEquals([], $this->readDownloads($this->getServedDocument($html)));
		$this->assertEquals(\main\MainSetting::$productionOrigin.'/ferme/41/archives', $document->querySelector('a')->getAttribute('href'));

		$this->assertEquals(5, $this->getDesktopDocument($html)->querySelectorAll('thead > tr > th')->length, 'une colonne par valeur au bureau, sans celle du bouton');

	}

	/** Le bureau garde ses colonnes, leurs textes et son bouton. */
	public function testTheDeskKeepsItsArchives(): void {

		$document = $this->getDesktopDocument($this->getList());

		$this->assertEquals(['Archive', 'Début', 'Fin', 'SHA256', 'Créée le', ''], array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('thead > tr > th'))));

		$this->assertEquals([
			['12', '01/07/2025', '31/12/2025', self::getSha256(12), '02/01/2026 à 14:05', 'Télécharger'],
			['11', '01/01/2025', '30/06/2025', self::getSha256(11), '03/07/2025 à 08:30', 'Télécharger'],
		], $this->readCells($document));

		$this->assertEquals([['/selling/archives:get?id=12', TRUE, TRUE], ['/selling/archives:get?id=11', TRUE, TRUE]], $this->readDownloads($document));

	}

	public function testNoArchiveSaysSo(): void {

		$document = $this->getPhoneDocument($this->getList([]));

		$this->assertTrue(str_contains($this->getPhoneText($document->body), 'Aucune archive de vos ventes'));
		$this->assertEquals([], $this->readCells($document));

	}

	private function getList(?array $archives = NULL): string {

		$archives ??= [
			$this->getArchive(12, '2025-07-01', '2025-12-31', '2026-01-02 14:05:00'),
			$this->getArchive(11, '2025-01-01', '2025-06-30', '2025-07-03 08:30:00'),
		];

		return new ArchiveUi()->getList(new \structure\Structure(['id' => 41]), new \Collection($archives));

	}

	private function getArchive(int $id, string $from, string $to, string $createdAt): Archive {
		return new Archive(['id' => $id, 'from' => $from, 'to' => $to, 'sha256' => self::getSha256($id), 'createdAt' => $createdAt]);
	}

	/** Une empreinte par archive : deux pareilles ne diraient pas laquelle un rang montre. */
	private static function getSha256(int $id): string {
		return hash('sha256', 'archive '.$id);
	}

	private function readCells(\Dom\HTMLDocument $document): array {
		return array_map(fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->children)), iterator_to_array($document->querySelectorAll('tbody > tr')));
	}

	private function readDownloads(\Dom\HTMLDocument $document): array {
		return array_map(
			fn(\Dom\Element $link) => [$link->getAttribute('href'), $link->hasAttribute('data-ajax-download'), $link->hasAttribute('data-waiter')],
			iterator_to_array($document->querySelectorAll('tbody a'))
		);
	}

}
?>
