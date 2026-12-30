<?php
namespace design;

/**
 * Test-sentinelle : un tableau qui défile de côté (`util-overflow`, `util-overflow-sm`, `util-overflow-xs`) ne
 * s'ajoute plus dans un fichier de présentation.
 *
 * Au téléphone, un tableau qu'on fait défiler de côté cache ses colonnes à droite, et la ligne qu'on lit n'y
 * tient jamais entière. Un écran s'y lit en rangs (`util-table-stack`, présenté sur /design). L'existant est
 * déclaré par fichier et par classes, en nombre de lignes, et ne peut que baisser. La déclaration nomme la classe et
 * sa largeur, avec le `stick-xs`, `stick-sm` ou `stick-md` qui tient une colonne en place sur la même ligne : un
 * suffixe changé, qui étend le défilement à d'autres largeurs, est donc un emploi nouveau. La page du design system,
 * qui les présente tous, se compte au fichier.
 *
 * La déclaration est prise sur `origin/main` à `58d1665991` le 2026-11-03 : `git grep -n -P
 * '(?<![\w-])util-overflow' origin/main -- '*.php'` rend 313 lignes dans 156 fichiers, dont 20 lignes de
 * commentaire et une de test, qui ne comptent pas ; les trois lignes de l'onglet Personnes et de la fiche d'une
 * personne (`base/hr/ui/Teammate.u.php`, `base/hr/ui/Absence.u.php`) partent avec le lot qui pose cette
 * sentinelle. Restent 290 lignes dans 151 fichiers. Les classes y sont entrées le 2026-12-23, sur les 261 lignes de
 * 118 fichiers qui restaient alors. Seuls les fichiers que git suit sont lus
 * (`\dev\SentinelLib::getFiles()`).
 *
 * Ce qu'elle ne voit pas, et qui reste à la relecture :
 * - une classe rendue par une méthode, sans son nom écrit dans le fichier qui l'emploie, ou posée par un script ;
 * - une ligne de commentaire qui ne commence pas par `//`, `*` ou `/*` ;
 * - un défilement posé hors du composant (`overflow-x: auto` dans une feuille de package) ;
 * - un `stick-*` posé sur une autre ligne que le défilement, ou sans lui.
 *
 * Lancement : dev/test package=design file=OverflowSentinel
 */
class OverflowSentinelTest extends \dev\SentinelTest {

	const RULE = 'overflow';

	const DESIGN = 'main/design/ui/Design.u.php';

	const DECLARED = [
		'accounting/account/ui/Account.u.php util-overflow-frame' => 1,
		'accounting/account/ui/Ancillary.u.php stick-xs util-overflow-xs' => 1,
		'accounting/asset/ui/Amortization.u.php stick-sm util-overflow-frame' => 1,
		'accounting/asset/ui/Amortization.u.php stick-sm util-overflow-sm' => 1,
		'accounting/asset/ui/Asset.u.php stick-sm util-overflow' => 1,
		'accounting/asset/ui/Register.u.php stick-sm util-overflow-lg' => 1,
		'accounting/asset/ui/Register.u.php stick-sm util-overflow-sm' => 2,
		'accounting/bank/ui/Import.u.php util-overflow-sm' => 1,
		'accounting/bank/ui/Import.u.php util-overflow-xs' => 1,
		'accounting/cash/ui/Archive.u.php util-overflow-md' => 1,
		'connector/edi/ui/Transmission.u.php stick-xs util-overflow-sm' => 1,
		'accounting/financialYear/ui/ClosingAccrual.u.php util-overflow' => 1,
		'accounting/financialYear/ui/ClosingDeferral.u.php util-overflow' => 1,
		'accounting/financialYear/ui/ClosingPrivateShare.u.php util-overflow' => 1,
		'accounting/financialYear/ui/ClosingSaleBreakdown.u.php util-overflow' => 2,
		'accounting/financialYear/ui/ClosingSelection.u.php util-overflow' => 1,
		'accounting/financialYear/ui/FinancialYear.u.php util-overflow' => 21,
		'accounting/invoicing/ui/Invoicing.u.php stick-xs util-overflow' => 1,
		'accounting/journal/ui/IncomeBook.u.php util-overflow-sm' => 1,
		'accounting/journal/ui/JournalCode.u.php util-overflow' => 1,
		'accounting/journal/ui/OperationRead.u.php stick-sm util-overflow-md' => 2,
		'accounting/journal/ui/Pattern.u.php util-overflow' => 1,
		'accounting/overview/ui/BalanceSheet.u.php stick-xs util-overflow-md' => 1,
		'accounting/overview/ui/IncomeStatement.u.php stick-xs util-overflow-frame' => 2,
		'accounting/overview/ui/ManagementFile.u.php stick-xs util-overflow-frame' => 1,
		'connector/pdp/ui/Address.u.php stick-sm util-overflow-md' => 1,
		'accounting/preaccounting/ui/Preaccounting.u.php stick-md util-overflow-md' => 1,
		'accounting/preaccounting/ui/Preaccounting.u.php util-overflow' => 1,
		'accounting/preaccounting/ui/Preaccounting.u.php util-overflow-xs' => 2,
		'accounting/preaccounting/ui/Purchase.u.php util-overflow' => 3,
		'accounting/preaccounting/ui/SaleAccount.u.php util-overflow' => 1,
		'accounting/preaccounting/view/index.v.php stick-md util-overflow-md' => 1,
		'accounting/projection/ui/Projection.u.php stick-xs util-overflow-lg util-overflow-xl' => 1,
		'accounting/projection/ui/Treasury.u.php stick-xs util-overflow-lg util-overflow-xl' => 1,
		'accounting/taxReturn/ui/Credit.u.php stick-sm util-overflow' => 1,
		'accounting/taxReturn/ui/Form2033.u.php stick-sm util-overflow' => 1,
		'accounting/taxReturn/ui/Line.u.php util-overflow-sm' => 1,
		'accounting/taxReturn/ui/TaxReturn.u.php stick-sm util-overflow' => 2,
		'accounting/thirdParty/ui/Csv.u.php util-overflow util-overflow-lg util-overflow-lg-content' => 1,
		'accounting/thirdParty/ui/ThirdParty.u.php stick-sm util-overflow-frame' => 1,
		'accounting/training/ui/BlockType.u.php util-overflow' => 4,
		'accounting/vat/ui/Cerfa.u.php util-overflow' => 1,
		'accounting/vat/ui/Cerfa.u.php util-overflow-sm' => 1,
		'accounting/vat/ui/DeclarationHistory.u.php util-overflow-sm' => 1,
		'accounting/vat/ui/Declaration.u.php stick-sm util-overflow-sm' => 1,
		'accounting/vat/ui/Vat.u.php stick-sm util-overflow-sm' => 1,
		'base/block/ui/BlockType.u.php util-overflow' => 2,
		'base/product/ui/Csv.u.php util-overflow-lg util-overflow-lg-content' => 1,
		'base/product/ui/Stock.u.php stick-xs util-overflow-xs' => 1,
		'base/product/ui/Variant.u.php util-overflow' => 1,
		'base/structure/ui/Member.u.php util-overflow-md' => 1,
		// Treize jours de prévisions en colonnes, pas un tableau : leurs courbes ne se lisent pas en rangs, et le défilement au téléphone a été retenu sur planche le 2026-11-08.
		'base/structure/ui/Weather.u.php util-overflow' => 1,
		'commercialisation/amap/ui/Contract.u.php util-overflow' => 1,
		'commercialisation/amap/ui/Subscription.u.php util-overflow' => 1,
		'commercialisation/catalog/ui/Offer.u.php util-overflow' => 1,
		'commercialisation/catalog/ui/Offer.u.php util-overflow-lg util-overflow-md' => 1,
		'commercialisation/catalog/ui/Offer.u.php util-overflow-sm util-overflow-xs' => 1,
		'commercialisation/quotation/ui/Region.u.php util-overflow' => 2,
		'commercialisation/selling/ui/Analyze.u.php util-overflow' => 1, // les mois de la structure et d'un client, à partir de 768 px : le téléphone les lit en rangs
		'commercialisation/selling/ui/Analyze.u.php util-overflow-lg' => 3, // la vue des douze mois seule : l'année se lit en rangs au téléphone
		'commercialisation/selling/ui/CompositionSeason.u.php util-overflow' => 1, // la grille des 52 semaines, rendue au-dessus de 768 px seulement (hide-sm-down) : le téléphone lit celle des douze mois, sans défilement
		'commercialisation/selling/ui/Csv.u.php util-overflow util-overflow-lg util-overflow-lg-auto' => 1,
		'commercialisation/selling/ui/Csv.u.php util-overflow-lg util-overflow-lg-auto' => 1,
		'commercialisation/selling/ui/History.u.php stick-xs util-overflow-sm' => 1,
		'commercialisation/selling/ui/Market.u.php util-overflow-sm' => 1,
		'commercialisation/selling/ui/Sale.u.php stick-xs util-overflow util-overflow-lg util-overflow-lg-content' => 1,
		'commercialisation/selling/ui/Sale.u.php stick-xs util-overflow-sm' => 1,
		'commercialisation/selling/ui/Sale.u.php util-overflow-md' => 1,
		'main/admin/ui/Statistic.u.php util-overflow' => 1,
		'main/design/ui/Design.u.php' => 46, // dont les fiches et les démos de util-overflow-lg-auto et util-overflow-lg-content
		'main/learning/ui/Course.u.php util-overflow' => 1,
		'main/learning/ui/Progress.u.php util-overflow' => 1,
		'main/learning/ui/Usage.u.php util-overflow' => 1,
		'main/main/ui/Csv.u.php util-overflow-lg util-overflow-lg-auto' => 1,
		'production/map/ui/Plan.u.php util-overflow' => 1,
		'production/planning/ui/HarvestWeek.u.php util-overflow-md' => 1,
		'production/planning/ui/TaskDay.u.php util-overflow-frame' => 1,
		'production/planning/ui/TaskYear.u.php util-overflow-frame' => 1,
		'crop/plant/ui/Analyze.u.php util-overflow-sm' => 1,
		'crop/plant/ui/Plant.u.php stick-xs util-overflow-xl' => 1,
		'crop/sequence/ui/Sequence.u.php stick-md util-overflow-md' => 1,
		'crop/series/ui/Analyze.u.php stick-xs util-overflow-lg' => 3,
		'crop/series/ui/Csv.u.php util-overflow-lg util-overflow-lg-auto' => 1,
		'crop/series/ui/Cultivation.u.php stick-md util-overflow-md' => 3,
		'crop/series/ui/Task.u.php util-overflow-md' => 2,
		'crop/series/ui/Task.u.php util-overflow-xs' => 2,
		'production/toolbox/ui/Composition.u.php util-overflow' => 1,
		// Le Tableau critère × variété de la synthèse d'un essai défile de côté au téléphone, la colonne des critères en
		// place : décidé par l'utilisateur le 2026-12-10, après la planche des deux formes (défilement ou bloc par critère).
		// Il défile aussi au-dessus : jusqu'à trente variétés, il déborde d'une tablette et d'un ordinateur.
		'production/trial/ui/Synthesis.u.php util-overflow' => 1,
	];

	public function init() {

		foreach(\dev\SentinelLib::getFiles('.php') as $file => $path) {

			if(str_ends_with($file, '.t.php')) {
				continue;
			}

			foreach(self::findOverflow(explode("\n", file_get_contents($path))) as $classes => $lines) {
				$this->addFound(self::RULE, ($file === self::DESIGN) ? $file : $file.' '.$classes, $lines);
			}

		}

	}

	/**
	 * Les lignes qui posent un défilement, sous les classes que chacune porte, triées. Une ligne est relevée une fois,
	 * quel que soit le nombre de classes qu'elle porte : la déclaration compte les lignes de `git grep`. Une ligne de
	 * commentaire ne pose aucune classe ; une classe assemblée en morceaux (`'util-overflow-'.$size`) compte sous son
	 * début.
	 *
	 * @param string[] $lines
	 * @return array<string, int[]>
	 */
	private static function findOverflow(array $lines): array {

		$found = [];

		foreach($lines as $position => $line) {

			if(preg_match('/^\s*(\/\/|\*|\/\*)/', $line) === 1) {
				continue;
			}

			preg_match_all('/(?<![\w-])(util-overflow(?:-[a-z]*)*|stick-(?:xs|sm|md)(?![\w-]))/', $line, $match);

			$classes = array_unique($match[0]);

			if(array_any($classes, fn(string $class) => str_starts_with($class, 'util-overflow'))) {
				sort($classes);
				$found[implode(' ', $classes)][] = $position + 1;
			}

		}

		return $found;

	}

	public function testDetectors(): void {

		$lines = explode("\n", <<<'PHP'
			$h .= '<div class="util-overflow-sm">';
			$h .= '<div class="util-overflow-xs stick-xs util-overflow">';
			// Sous 576 px, le tableau défile dans son cadre (`util-overflow-sm`).
			 * `util-overflow-sm` garde la frise lisible.
			$h .= '<div class="my-util-overflow">';
			$h .= '<div class="util-overflow-'.$size.'">';
			$h .= '<table class="stick-xs">';
			$h .= '<div class="util-overflow-sm"><table class="tr-even stick-sm"><div class="util-overflow-sm">';
			$h .= '<div class="util-overflow-md">';
			$h .= '<div class="'.($isWide ? 'util-overflow-sm' : '').'">';
			$h .= '<div class="util-overflow-sm"><table class="stick-smart">';
			PHP);

		$this->assertEquals([
			'util-overflow-sm' => [1, 10, 11],
			'stick-xs util-overflow util-overflow-xs' => [2],
			'util-overflow-' => [6],
			'stick-sm util-overflow-sm' => [8],
			'util-overflow-md' => [9],
		], self::findOverflow($lines));

	}

	/**
	 * Le nombre de lignes ne bouge pas quand une classe en remplace une autre : seule la clé le dit.
	 */
	public function testClassesChanged(): void {

		foreach([
			'util-overflow-sm' => [[], []],
			'util-overflow-md' => [['x.u.php util-overflow-md (1 pour 0 déclarée(s), lignes 1)'], ['x.u.php util-overflow-sm (absent de l\'arbre']],
			'util-overflow-sm stick-sm' => [['x.u.php stick-sm util-overflow-sm (1 pour 0 déclarée(s), lignes 1)'], ['x.u.php util-overflow-sm (absent de l\'arbre']],
		] as $class => [$new, $stale]) {

			$found = [];

			foreach(self::findOverflow(['<div class="'.$class.'">']) as $classes => $lines) {
				array_push($found, ...array_map(fn(int $line) => 'x.u.php '.$classes.':'.$line, $lines));
			}

			$result = \dev\SentinelLib::compare($found, ['x.u.php util-overflow-sm' => 1]);

			$this->assertEquals([$new, $stale], [$result['new'], array_map(fn(string $line) => strtok($line, ','), $result['stale'])], $class);

		}

	}

	public function testOverflow(): void {
		$this->assertRatchet(self::RULE, self::DECLARED, 'un tableau qui défile de côté (util-overflow) ne s\'ajoute pas : sous 768 px, l\'écran se lit en rangs (util-table-stack, /design). Une déclaration nomme le fichier et les classes de la ligne, largeur comprise : une largeur qui s\'étend se remet, une largeur qui se réduit change la clé de sa ligne, un défilement retiré emporte la sienne');
	}

}
?>
