<?php
return new class extends \data\UpgradeLib {

	/*
	 * La culture au référentiel du ministère pour le registre phytosanitaire (chantier prod, lot phyto-oepp) : une colonne
	 * `oepp` sur les espèces et sur les variétés du référentiel, que `\reference\OeppLib::CULTURES` traduit en dénomination
	 * et en code OEPP. Les variétés des structures reçoivent la leur de `MigrateLib::do379()`.
	 *
	 * La reprise s'écrit en SQL : elle se joue avant le code qui déclare les colonnes. Chaque valeur se recopie au moment où
	 * sa colonne se pose, et seulement là : rejouée, une recopie remettrait ce que l'équipe aurait corrigé depuis.
	 *
	 * Les espèces : 89 au nom ou à l'alias exact d'une dénomination, 64 par trois règles (un fruit à son arbre, un nom court
	 * à la seule dénomination qui le précise, une fleur à couper aux cultures ornementales) et 11 tranchées une à une, le
	 * 2026-12-18. Les 16 autres n'ont pas de dénomination au référentiel et sortent sous leur nom. Les variétés de laitue et
	 * de courge, lues sur leur nom et leurs noms d'usage, prennent le type qu'il désigne, les autres suivent leur espèce.
	 */

	// Code culture du ministère => fqn des espèces du référentiel.
	private const PLANTS = [
		20101 => ['kiwi'],
		20501 => ['orange'],
		20502 => ['citron'],
		20504 => ['pomelo'],
		20505 => ['mandarine'],
		20506 => ['clementine'],
		20508 => ['kumquat'],
		21001 => ['amande'],
		21501 => ['cassis'],
		21502 => ['myrtille'],
		21503 => ['groseille'],
		21504 => ['sureau'],
		22001 => ['cerise'],
		23001 => ['figue'],
		23501 => ['framboise'],
		23502 => ['mure'],
		24501 => ['noix'],
		25501 => ['peche'],
		25502 => ['abricot'],
		26001 => ['pomme'],
		26002 => ['poire'],
		26003 => ['coing'],
		26501 => ['prune'],
		26502 => ['jujube'],
		26505 => ['mirabelle'],
		27001 => ['vigne'],
		27501 => ['kaki'],
		28001 => ['grenade'],
		28501 => ['pistache'],
		30104 => ['patate-douce'],
		30201 => ['gombo'],
		51001 => ['avoine'],
		51002 => ['ble'],
		51010 => ['orge'],
		51012 => ['seigle'],
		51101 => ['sarrasin'],
		51102 => ['amarante'],
		51501 => ['chanvre'],
		52003 => ['moutarde'],
		52005 => ['bourrache'],
		52007 => ['lin'],
		52503 => ['feverole'],
		52504 => ['lupin'],
		54501 => ['luzerne'],
		54503 => ['vesce'],
		55501 => ['mais'],
		55502 => ['millet'],
		55601 => ['sorgho'],
		56501 => ['pomme-de-terre'],
		58001 => ['soja'],
		59001 => ['tournesol'],
		61001 => ['artichaut'],
		61002 => ['cardon'],
		61501 => ['asperge'],
		61701 => ['betterave'],
		62001 => ['carotte'],
		62002 => ['panais'],
		62003 => ['raifort'],
		62004 => ['topinambour'],
		62501 => ['celeri-rave'],
		62502 => ['celeri-branche'],
		62503 => ['fenouil'],
		62504 => ['rhubarbe'],
		63001 => ['champignon-de-paris'],
		63201 => ['concombre'],
		63202 => ['courgette'],
		63203 => ['cornichon'],
		63204 => ['patisson'],
		63601 => ['endive'],
		64101 => ['chou-fleur'],
		64102 => ['chou-romanesco'],
		64103 => ['chou-brocoli'],
		64202 => ['chou-pak-choi', 'chou-pe-tsai'],
		64203 => ['chou-kale'],
		64301 => ['chou-blanc', 'chou-de-milan', 'chou-pointu', 'chou-rouge'],
		64302 => ['chou-de-bruxelles'],
		64401 => ['chou-rave'],
		64601 => ['cresson'],
		65001 => ['epinard'],
		65002 => ['blette'],
		65501 => ['fraise'],
		65602 => ['haricot'],
		65701 => ['pois'],
		65704 => ['feve'],
		66002 => ['laitue'],
		66003 => ['chicoree-scarole'],
		66004 => ['chicoree-frisee'],
		66005 => ['mache'],
		66006 => ['roquette-cultivee'],
		67501 => ['melon'],
		67502 => ['pasteque'],
		67503 => ['courge'],
		67701 => ['navet'],
		67702 => ['rutabaga'],
		67703 => ['radis-botte', 'radis-rave'],
		68001 => ['oignon'],
		68002 => ['ail'],
		68003 => ['echalote'],
		68401 => ['poireau'],
		68403 => ['ciboule-de-chine'],
		68601 => ['poivron'],
		68602 => ['piment'],
		69501 => ['tomate'],
		69502 => ['aubergine'],
		72001 => ['anemone', 'campanule', 'celosie', 'chrysantheme', 'cosmos', 'dahlia', 'delphinium', 'digitale', 'eucalyptus', 'hibiscus', 'immortelle', 'marguerite', 'muflier', 'narcisse', 'nigelle', 'pivoine', 'pois-de-senteur', 'reine-marguerite', 'renoncule', 'rudbeckia', 'scabieuse', 'statice', 'tulipe', 'zinnia'],
		91003 => ['achillee-millefeuille'],
		91004 => ['aneth'],
		91014 => ['romarin'],
		91016 => ['safran'],
		91019 => ['sarriette'],
		91022 => ['sauge'],
		91029 => ['calendula'],
		91034 => ['thym'],
		91045 => ['gingembre'],
		91046 => ['basilic'],
		91048 => ['bleuet'],
		91052 => ['camomille'],
		91053 => ['capucine'],
		91058 => ['celeri-couper'],
		91059 => ['cerfeuil'],
		91062 => ['ciboulette'],
		91064 => ['consoude'],
		91065 => ['coquelicot'],
		91067 => ['coriandre'],
		91071 => ['curcuma'],
		91076 => ['estragon'],
		91092 => ['hysope'],
		91100 => ['lavande'],
		91102 => ['liveche'],
		91104 => ['marjolaine'],
		91109 => ['melisse'],
		91110 => ['menthe'],
		91113 => ['monarde'],
		91115 => ['origan'],
		91116 => ['oseille'],
		91122 => ['persil'],
	];

	// Code culture du ministère => fqn des variétés du référentiel, de laitue et de courge.
	private const VARIETIES = [
		66001 => ['laitue-4-saisons', 'laitue-abellina', 'laitue-adicamp', 'laitue-agribel', 'laitue-alborada', 'laitue-amaroza', 'laitue-amboise', 'laitue-analotta', 'laitue-appia', 'laitue-barnabie', 'laitue-basidra', 'laitue-beurre-pommee', 'laitue-blonde-paris', 'laitue-blonde-st-etienne', 'laitue-boussole', 'laitue-canasta', 'laitue-caneira', 'laitue-celistra', 'laitue-craquerelle-midi', 'laitue-decision', 'laitue-diamantinas', 'laitue-doree-printemps', 'laitue-eduardo', 'laitue-eiffel', 'laitue-ferega', 'laitue-forellenschluss', 'laitue-fripone', 'laitue-gambetta', 'laitue-gatsbi', 'laitue-gentile', 'laitue-gilmore', 'laitue-gloire-dauphine', 'laitue-gloire-nantes', 'laitue-godzilla', 'laitue-goldorac-f1', 'laitue-gordini', 'laitue-gotham', 'laitue-goutte-sang', 'laitue-grasse-morges', 'laitue-grosse-blonde-paresseuse', 'laitue-gylona', 'laitue-imanis', 'laitue-impression', 'laitue-jerrican', 'laitue-kagraner-sommer-2', 'laitue-kyra', 'laitue-liboga', 'laitue-lioba', 'laitue-magenta', 'laitue-marinski', 'laitue-merveille-4-saisons', 'laitue-merveille-hiver', 'laitue-merveille-verano', 'laitue-mineral', 'laitue-mouchetee-salasc', 'laitue-nolanie', 'laitue-oceanis', 'laitue-olana', 'laitue-orane', 'laitue-oreille-diable', 'laitue-ovation', 'laitue-ozeka', 'laitue-parabella', 'laitue-parris-island', 'laitue-pasquier', 'laitue-pierre-benite', 'laitue-pommee-bon-jardinier', 'laitue-queue-truite', 'laitue-rafale', 'laitue-reine-glaces', 'laitue-reine-mai', 'laitue-romaine-jeluna', 'laitue-romaine-rouge-hiver', 'laitue-rouge-grenobloise', 'laitue-salurek', 'laitue-sinisa', 'laitue-sucrine-elizium', 'laitue-summertime', 'laitue-takoda', 'laitue-transpero', 'laitue-tregoney', 'laitue-verano', 'laitue-vicary', 'laitue-voreysienne', 'laitue-zoraga'],
		66002 => ['laitue-alonix', 'laitue-angelix', 'laitue-animix', 'laitue-arturo', 'laitue-avenir', 'laitue-azerix', 'laitue-belesai', 'laitue-boucan', 'laitue-calibai', 'laitue-cantarix', 'laitue-cocarde', 'laitue-cressonette', 'laitue-cressonnette-maroc', 'laitue-dakarai', 'laitue-delinice', 'laitue-floranice', 'laitue-hussarde', 'laitue-kiela', 'laitue-kiley', 'laitue-kinesic', 'laitue-kirinia', 'laitue-kisheri', 'laitue-lenir', 'laitue-lollo-bionda', 'laitue-lollo-rossa', 'laitue-macane', 'laitue-multifeuille', 'laitue-renarde', 'laitue-salad-bowl-rouge', 'laitue-salad-bowl-verte', 'laitue-salanova', 'laitue-sammir', 'laitue-strubelpeter', 'laitue-tanakan'],
		67503 => ['courge-amoro-f1', 'courge-angelique', 'courge-atlantic-giant', 'courge-betty-blue-f1', 'courge-bleu-hongrie', 'courge-blue-ballet', 'courge-buttercup', 'courge-buttercup-burgess', 'courge-cha-cha-f1', 'courge-fictor', 'courge-flat-white-boer', 'courge-flexi-kuri-f1', 'courge-galeuse-eysines', 'courge-galeuse-maroc', 'courge-giraumon', 'courge-green-hokkaido', 'courge-hokkaido', 'courge-iron-cap-f1', 'courge-jack-o-lantern', 'courge-kabocha', 'courge-kaori-kuri-f1', 'courge-marina-di-chioggia', 'courge-maxima-bleu-hongrie', 'courge-nelson-f1', 'courge-olive', 'courge-orange-summer-f1', 'courge-red-kuri', 'courge-rouge-vif-etampes', 'courge-shiatsu-f1', 'courge-solor', 'courge-sombra-f1', 'courge-spring-light-f1', 'courge-turban-turc', 'courge-uchiki-kuri', 'courge-vert-olive'],
		67504 => ['courge-early-butternut', 'courge-early-butternut-plus', 'courge-eliana-f1', 'courge-havana-f1', 'courge-honeynut', 'courge-libeccio-f1', 'courge-noix-beurre', 'courge-nutterbutter', 'courge-queen-amann', 'courge-tibello-f1', 'courge-tivano-f1', 'courge-violina', 'courge-vivor-f1', 'courge-waltham'],
		67506 => ['courge-albenga', 'courge-canada-mezoides', 'courge-carat', 'courge-futsu-black', 'courge-jaspee-vendee', 'courge-longue-nice', 'courge-manosk-f1', 'courge-melonette-jaspee-vendee', 'courge-muski-teeny', 'courge-musquee-provence', 'courge-pleine-naples', 'courge-sucrine-berry', 'courge-tromba-albenga'],
		67507 => ['courge-orangetti-f1', 'courge-spaghetti-orangetti-f1', 'courge-spaghetti-vegetal'],
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'referencePlant', 'oepp') === FALSE or
				\data\SchemaLib::hasColumn($base, 'referencePlantVariety', 'oepp') === FALSE
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'referencePlant', 'oepp') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`referencePlant` ADD COLUMN oepp INT UNSIGNED NULL AFTER aliases, ALGORITHM=INSTANT');
				$this->fill($base, 'referencePlant', self::PLANTS);
			}

			if(\data\SchemaLib::hasColumn($base, 'referencePlantVariety', 'oepp') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`referencePlantVariety` ADD COLUMN oepp INT UNSIGNED NULL AFTER tags, ALGORITHM=INSTANT');
				$this->fill($base, 'referencePlantVariety', self::VARIETIES);
			}

		}

	}

	private function fill(string $base, string $table, array $fqnsByCode): void {

		foreach($fqnsByCode as $code => $fqns) {
			\data\SchemaLib::exec('UPDATE `'.$base.'`.`'.$table.'` SET oepp = '.$code.' WHERE fqn IN (\''.implode('\', \'', $fqns).'\')');
		}

	}

};
?>
