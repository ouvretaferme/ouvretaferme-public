<?php
namespace plant;

/**
 * Une fournée d'espèces qui entre au référentiel, puis dans chaque structure.
 *
 * Trois temps, dans cet ordre : le référentiel, le rattachement de ce que les structures ont déjà saisi, puis la
 * copie dans chaque structure. Le rattachement vient avant la copie parce qu'il écrit le fqn : une espèce créée à
 * la main n'en a pas, la copie ne la reconnaîtrait pas et la doublerait. Les structures qui cultivent déjà une
 * espèce de la fournée sont justement celles qui l'ont saisie elles-mêmes, et c'est là que les relevés de prix ont
 * leurs données.
 *
 * Une fournée est indexée par fqn, et chaque espèce y porte `name`, `family` (un fqn), `color`, `cycle`, `organ`,
 * `usages` (des colonnes `usage*`), `names` et `accepted`. `aliases`, `storage` et `oepp` sont facultatifs : sans eux,
 * l'espèce n'a pas d'autre nom, ne se conserve pas et n'a pas de culture au référentiel du ministère.
 *
 * `names` nomme l'espèce dans un nom saisi, en minuscules et sans accents. Un nom entier (« rose d inde ») y désigne
 * l'espèce à lui seul, avant tout mot : ce qu'il porte ne se compare plus aux autres espèces. À défaut, un de ces mots
 * doit être présent, et un nom qui en porte de deux espèces ne se tranche pas. `accepted` est ce qu'on tolère autour :
 * un seul mot inconnu et l'on renonce, parce qu'il peut être ce qui distingue. « Immortelle italienne » (Helichrysum
 * italicum, la plante curry) n'est pas l'immortelle à bractées, et « grande camomille » (Tanacetum parthenium) n'est
 * pas une camomille. Les noms écartés sont rendus dans le compte rendu, c'est de là que sort la fournée suivante.
 *
 * Tout se rejoue sans dommage : rien n'est recréé, et un rattachement déjà écrit sort des candidats (référence
 * renseignée). Sans `$write`, rien n'est écrit et le compte rendu dit ce qui le serait.
 */
class PlantReferenceLib {

	const USAGES = ['usageVegetable', 'usageFruit', 'usageSmallFruit', 'usageFlower', 'usageAromatic', 'usageMushroom', 'usageField'];

	// La couleur d'une espèce à qui personne n'en a donné (`plant.yml`)
	const COLOR_DEFAULT = '#373737';

	/*
	 * Des noms saisis par les structures qui désignent une espèce que le référentiel avait déjà, du nom entier en
	 * minuscules et sans accents au fqn (décidé le 2026-12-26). L'espèce de la structure renvoie à celle du référentiel
	 * et n'en porte jamais le `fqn`, même quand la structure n'a pas l'espèce : « Radicchio » n'est pas le nom de la
	 * chicorée sauvage.
	 *
	 * Les suivants viennent des noms relevés chez les structures, avec leurs pluriels (décidé le 2026-12-29). Aucune sorte n'y
	 * entre, ni potimarron ni tomate cerise : elle garde ses prix à part de ceux de son espèce. « Roquette » non plus, des
	 * structures y rangeant la roquette sauvage, une autre plante.
	 */
	const NAMES = [
		'echalion' => 'echalote',
		'echallion' => 'echalote',
		'chicoree rouge' => 'chicoree-sauvage',
		'chicoree pain de sucre' => 'chicoree-sauvage',
		'chicoree chioggia' => 'chicoree-sauvage',
		'pain de sucre' => 'chicoree-sauvage',
		'radicchio' => 'chicoree-sauvage',
		'prunus avium' => 'cerise',

		'abricotier' => 'abricot',
		'abricotiers' => 'abricot',
		'amaranthe' => 'amarante',
		'amaranthes' => 'amarante',
		'calendula' => 'calendula',
		'calendulas' => 'calendula',
		'calendula officinalis' => 'calendula',
		'soucis' => 'calendula',
		'chou cabus blanc' => 'chou-blanc',
		'choux cabus blancs' => 'chou-blanc',
		'brocoli' => 'chou-brocoli',
		'brocolis' => 'chou-brocoli',
		'chou pak choi' => 'chou-pak-choi',
		'choux pak choi' => 'chou-pak-choi',
		'pak choi' => 'chou-pak-choi',
		'pak choy' => 'chou-pak-choi',
		'chou chinois' => 'chou-pe-tsai',
		'choux chinois' => 'chou-pe-tsai',
		'chou pe tsai' => 'chou-pe-tsai',
		'choux pe tsai' => 'chou-pe-tsai',
		'pe tsai' => 'chou-pe-tsai',
		'choux rave' => 'chou-rave',
		'choux raves' => 'chou-rave',
		'chrysantheme' => 'chrysantheme',
		'chrysanthemes' => 'chrysantheme',
		'ciboule' => 'ciboule-de-chine',
		'ciboules' => 'ciboule-de-chine',
		'oignon ciboule' => 'ciboule-de-chine',
		'oignons ciboules' => 'ciboule-de-chine',
		'pourpier d hiver' => 'claytone-cuba',
		'courges' => 'courge',
		'dalhia' => 'dahlia',
		'dalhias' => 'dahlia',
		'echalotte' => 'echalote',
		'echalottes' => 'echalote',
		'epinards' => 'epinard',
		'feves' => 'feve',
		'figuier' => 'figue',
		'figuiers' => 'figue',
		'fraises' => 'fraise',
		'framboisier' => 'framboise',
		'framboisiers' => 'framboise',
		'okra' => 'gombo',
		'rabiole' => 'navet',
		'rabioles' => 'navet',
		'noyer' => 'noix',
		'noyers' => 'noix',
		'ognon' => 'oignon',
		'ognons' => 'oignon',
		'shiso' => 'perilla',
		'poireaux' => 'poireau',
		'petit pois' => 'pois',
		'petits pois' => 'pois',
		'pommier' => 'pomme',
		'pommiers' => 'pomme',
		'prunier' => 'prune',
		'pruniers' => 'prune',
		'radis d hiver' => 'radis-rave',
		'radis hiver' => 'radis-rave',
		'aster de chine' => 'reine-marguerite',
		'asters de chine' => 'reine-marguerite',
		'rudbekia' => 'rudbeckia',
		'rudbekias' => 'rudbeckia',
		'chou rutabaga' => 'rutabaga',
		'choux rutabagas' => 'rutabaga',
		'sariette' => 'sarriette',
		'sariettes' => 'sarriette',
		'limonium' => 'statice',
		'raisin' => 'vigne',
		'raisins' => 'vigne',
		'zinnia elegans' => 'zinnia',
	];

	/*
	 * L'arbre et le fruit vont sous la même espèce, comme « mirabellier » sous la mirabelle : les relevés de prix les
	 * cotent au même grain. Le pomelo prend aussi « pamplemousse », le nom que lui donnent les étals.
	 *
	 * `accepted` reste vide : la simulation du 2026-11-30 sur la base de développement n'a trouvé aucun nom saisi qui
	 * porte un de ces mots. « Orange » et « citron » nomment aussi une couleur et un goût, et « carotte orange » ou
	 * « thym citron » portent un mot hors de la fournée, qui les écarte.
	 */
	const FRUITS = [
		'amande' => [
			'name' => 'Amande',
			'family' => 'rosaceae',
			'color' => '#d9a766',
			'names' => ['amande', 'amandes', 'amandier', 'amandiers'],
			'accepted' => [],
		],
		'citron' => [
			'name' => 'Citron',
			'family' => 'rutaceae',
			'color' => '#fada2a',
			'names' => ['citron', 'citrons', 'citronnier', 'citronniers'],
			'accepted' => [],
		],
		'clementine' => [
			'name' => 'Clémentine',
			'family' => 'rutaceae',
			'color' => '#e5520c',
			'names' => ['clementine', 'clementines', 'clementinier', 'clementiniers'],
			'accepted' => [],
		],
		'grenade' => [
			'name' => 'Grenade',
			'family' => 'lythraceae',
			'color' => '#c02233',
			'names' => ['grenade', 'grenades', 'grenadier', 'grenadiers'],
			'accepted' => [],
		],
		'jujube' => [
			'name' => 'Jujube',
			'family' => 'rhamnaceae',
			'color' => '#a8321f',
			'names' => ['jujube', 'jujubes', 'jujubier', 'jujubiers'],
			'accepted' => [],
		],
		'kaki' => [
			'name' => 'Kaki',
			'family' => 'ebenaceae',
			'color' => '#fd8600',
			'names' => ['kaki', 'kakis', 'plaqueminier', 'plaqueminiers'],
			'accepted' => [],
		],
		'kumquat' => [
			'name' => 'Kumquat',
			'family' => 'rutaceae',
			'color' => '#fb9a1e',
			'names' => ['kumquat', 'kumquats'],
			'accepted' => [],
		],
		'mandarine' => [
			'name' => 'Mandarine',
			'family' => 'rutaceae',
			'color' => '#ffb347',
			'names' => ['mandarine', 'mandarines', 'mandarinier', 'mandariniers'],
			'accepted' => [],
		],
		'orange' => [
			'name' => 'Orange',
			'family' => 'rutaceae',
			'color' => '#f99b1f',
			'names' => ['orange', 'oranges', 'oranger', 'orangers'],
			'accepted' => [],
		],
		'pistache' => [
			'name' => 'Pistache',
			'family' => 'anacardiaceae',
			'color' => '#93bc3c',
			'names' => ['pistache', 'pistaches', 'pistachier', 'pistachiers'],
			'accepted' => [],
		],
		'pomelo' => [
			'name' => 'Pomelo',
			'family' => 'rutaceae',
			'color' => '#d7dc5e',
			'names' => ['pomelo', 'pomelos', 'pamplemousse', 'pamplemousses', 'pamplemoussier', 'pamplemoussiers'],
			'accepted' => [],
		],
	];

	/*
	 * Les 27 espèces de `migration/2026-12-27-bibliotheque-especes.php`, parmi les plus saisies à la main par les
	 * structures : `names` et `accepted` viennent des noms qu'elles ont écrits. « Oeillet » figure à côté de « Œillet »
	 * dans `aliases` : la recherche ne lit pas la ligature comme deux lettres.
	 *
	 * `oepp` porte la culture qui a le nom de l'espèce, ou les cultures ornementales pour une fleur à couper, comme
	 * `migration/2026-12-18-phyto-oepp.php`. Quatre espèces n'en ont pas, dans le doute, un code faux allant au registre
	 * phytosanitaire d'un producteur : la culture du même nom vaut pour une autre plante (la tagète) ou pour une seule de
	 * celles que l'espèce réunit (le millepertuis), le pavot en a deux, l'alchémille aucune.
	 *
	 * Les clés ne changent plus une fois ce script joué : son `check()` les compte, et une clé ajoutée le remettrait à
	 * jouer. Une autre fournée prend sa propre liste et son propre script.
	 */
	const SPECIES = [
		'alchemille' => [
			'name' => 'Alchémille',
			'aliases' => 'Alchemilla',
			'family' => 'rosaceae',
			'color' => '#b8c04a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower', 'usageAromatic'],
			'names' => ['alchemille', 'alchemilla'],
			'accepted' => ['mollis'],
		],
		'ammi' => [
			'name' => 'Ammi',
			'family' => 'apiaceae',
			'color' => '#8fae6b',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['ammi', 'ammis'],
			'accepted' => ['majus', 'visnaga'],
		],
		'ancolie' => [
			'name' => 'Ancolie',
			'aliases' => 'Aquilegia',
			'family' => 'ranunculaceae',
			'color' => '#6a4fc0',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['ancolie', 'ancolies', 'aquilegia'],
			'accepted' => [],
		],
		'armoise' => [
			'name' => 'Armoise',
			'aliases' => 'Artemisia',
			'family' => 'asteraceae',
			'color' => '#8a9a72',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower', 'usageAromatic'],
			'oepp' => 91008,
			'names' => ['armoise', 'artemisia', 'armoises'],
			'accepted' => ['commune'],
		],
		'bupleurum' => [
			'name' => 'Buplèvre',
			'aliases' => 'Bupleurum',
			'family' => 'apiaceae',
			'color' => '#b5bf3f',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['buplevre', 'bupleurum', 'buplevres'],
			'accepted' => ['rotundifolium'],
		],
		'cerinthe' => [
			'name' => 'Cerinthe',
			'family' => 'boraginaceae',
			'color' => '#5a4f9e',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['cerinthe', 'cerinthes'],
			'accepted' => [],
		],
		'craspedia' => [
			'name' => 'Craspedia',
			'aliases' => 'Craspédie',
			'family' => 'asteraceae',
			'color' => '#e8c21c',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['craspedia', 'craspedie', 'craspedias'],
			'accepted' => [],
		],
		'didiscus' => [
			'name' => 'Didiscus',
			'aliases' => 'Trachymene',
			'family' => 'araliaceae',
			'color' => '#7fa3d6',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['didiscus', 'trachymene'],
			'accepted' => [],
		],
		'echinacee' => [
			'name' => 'Échinacée',
			'aliases' => 'Echinacea',
			'family' => 'asteraceae',
			'color' => '#c4679b',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower', 'usageAromatic'],
			'oepp' => 91074,
			'names' => ['echinacee', 'echinacea', 'echinacees'],
			'accepted' => ['pourpre', 'purpurea'],
		],
		'echinops' => [
			'name' => 'Echinops',
			'aliases' => 'Boule azurée',
			'family' => 'asteraceae',
			'color' => '#5f7fc0',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['echinops', 'boule azuree'],
			'accepted' => ['ritro'],
		],
		'giroflee' => [
			'name' => 'Giroflée',
			'aliases' => 'Matthiola',
			'family' => 'brassicaceae',
			'color' => '#c98bbd',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['giroflee', 'giroflees', 'matthiola'],
			'accepted' => [],
		],
		'glaieul' => [
			'name' => 'Glaïeul',
			'family' => 'iridaceae',
			'color' => '#d9577a',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['glaieul', 'glaieuls'],
			'accepted' => [],
		],
		'gomphrena' => [
			'name' => 'Gomphrena',
			'aliases' => 'Gomphrène',
			'family' => 'amaranthaceae',
			'color' => '#b03a8c',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['gomphrena', 'gomphrene', 'gomphrenes'],
			'accepted' => [],
		],
		'guimauve' => [
			'name' => 'Guimauve',
			'family' => 'malvaceae',
			'color' => '#d9a3b8',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'oepp' => 91090,
			'names' => ['guimauve', 'guimauves'],
			'accepted' => ['officinale'],
		],
		'gypsophile' => [
			'name' => 'Gypsophile',
			'aliases' => 'Gypsophila',
			'family' => 'caryophyllaceae',
			'color' => '#b8a9b5',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['gypsophile', 'gypsophila', 'gypsophiles'],
			'accepted' => ['annuel', 'vivace'],
		],
		'lisianthus' => [
			'name' => 'Lisianthus',
			'aliases' => 'Eustoma',
			'family' => 'gentianaceae',
			'color' => '#8b6fc0',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['lisianthus', 'eustoma'],
			'accepted' => [],
		],
		'mauve' => [
			'name' => 'Mauve',
			'family' => 'malvaceae',
			'color' => '#a05fb0',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower', 'usageAromatic'],
			'oepp' => 91107,
			'names' => ['mauve', 'mauves'],
			'accepted' => ['de', 'mauritanie', 'sylvestre', 'des', 'bois'],
		],
		'millepertuis' => [
			'name' => 'Millepertuis',
			'aliases' => 'Hypericum',
			'family' => 'hypericaceae',
			'color' => '#e3b51f',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower', 'usageAromatic'],
			'names' => ['millepertuis', 'hypericum', 'hypericums'],
			'accepted' => [],
		],
		'molucelle' => [
			'name' => 'Molucelle',
			'aliases' => 'Cloches d\'Irlande, Moluccella',
			'family' => 'lamiaceae',
			'color' => '#8fc45a',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['molucelle', 'moluccella', 'molucelles', 'cloches d irlande'],
			'accepted' => [],
		],
		'nielle-des-bles' => [
			'name' => 'Nielle des blés',
			'aliases' => 'Agrostemma',
			'family' => 'caryophyllaceae',
			'color' => '#c07fc0',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['nielle', 'agrostemma', 'nielles'],
			'accepted' => ['des', 'bles'],
		],
		'oeillet' => [
			'name' => 'Œillet',
			'aliases' => 'Oeillet, Dianthus',
			'family' => 'caryophyllaceae',
			'color' => '#e07a94',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['oeillet', 'dianthus', 'oeillets'],
			'accepted' => ['chabaud'],
		],
		'oeillet-de-poete' => [
			'name' => 'Œillet de poète',
			'aliases' => 'Oeillet de poète, Dianthus barbatus',
			'family' => 'caryophyllaceae',
			'color' => '#c4365f',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['oeillet de poete', 'oeillet du poete', 'oeillet des poetes', 'dianthus barbatus', 'oeillet de poete dianthus barbatus', 'oeillets de poete'],
			'accepted' => [],
		],
		'orlaya' => [
			'name' => 'Orlaya',
			'family' => 'apiaceae',
			'color' => '#b9c2a5',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['orlaya'],
			'accepted' => ['grandiflora'],
		],
		'pavot' => [
			'name' => 'Pavot',
			'family' => 'papaveraceae',
			'color' => '#a8578f',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'names' => ['pavot', 'pavots'],
			'accepted' => ['annuel', 'd', 'islande'],
		],
		'phlox' => [
			'name' => 'Phlox',
			'family' => 'polemoniaceae',
			'color' => '#d77fb0',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['phlox'],
			'accepted' => ['drummondii', 'annuel', 'vivace'],
		],
		'rose' => [
			'name' => 'Rose',
			'aliases' => 'Rosier',
			'family' => 'rosaceae',
			'color' => '#d9486a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 73001,
			'names' => ['rose', 'rosier', 'roses', 'rosiers'],
			'accepted' => ['de', 'provins', 'damas'],
		],
		'tagete' => [
			'name' => 'Tagète',
			'aliases' => 'Œillet d\'Inde, Oeillet d\'Inde, Rose d\'Inde',
			'family' => 'asteraceae',
			'color' => '#f08a1c',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'names' => ['tagete', 'tagette', 'tagetes', 'oeillet d inde', 'rose d inde'],
			'accepted' => ['passion'],
		],
	];

	/*
	 * Les dix espèces de `migration/2026-12-28-bibliotheque-especes-illustratrice.php`. Leurs clés ne changent plus une
	 * fois ce script joué, comme celles de `SPECIES`.
	 *
	 * Deux n'ont pas de culture au ministère, dans le doute : la caseille, qu'aucune culture ne nomme, et la pensée, la
	 * culture de ce nom étant la seule pensée sauvage.
	 */
	const SPECIES_ILLUSTRATED = [
		'arachide' => [
			'name' => 'Arachide',
			'aliases' => 'Cacahuète',
			'family' => 'fabaceae',
			'color' => '#c8985a',
			'cycle' => Plant::ANNUAL,
			'organ' => Plant::FRUIT,
			'usages' => ['usageVegetable'],
			'oepp' => 56001,
			'names' => ['arachide', 'cacahuete', 'arachides', 'cacahuetes', 'cacahouete'],
			'accepted' => [],
		],
		'caseille' => [
			'name' => 'Caseille',
			'aliases' => 'Casseille',
			'family' => 'grossulariaceae',
			'color' => '#3a2440',
			'cycle' => Plant::PERENNIAL,
			'organ' => Plant::FRUIT,
			'usages' => ['usageSmallFruit'],
			'names' => ['caseille', 'casseille', 'caseilles', 'casseilles'],
			'accepted' => [],
		],
		'chayotte' => [
			'name' => 'Chayotte',
			'aliases' => 'Chayote, Christophine, Chouchou',
			'family' => 'cucurbitaceae',
			'color' => '#9fbf5a',
			'cycle' => Plant::PERENNIAL,
			'organ' => Plant::FRUIT,
			'usages' => ['usageVegetable'],
			'storage' => 8,
			'oepp' => 63205,
			'names' => ['chayotte', 'chayote', 'christophine', 'chouchou', 'chayottes', 'christophines'],
			'accepted' => [],
		],
		'noisette' => [
			'name' => 'Noisette',
			'aliases' => 'Noisetier',
			'family' => 'betulaceae',
			'color' => '#a56a34',
			'cycle' => Plant::PERENNIAL,
			'organ' => Plant::FRUIT,
			'usages' => ['usageFruit'],
			'oepp' => 24001,
			'names' => ['noisette', 'noisetier', 'noisettes', 'noisetiers'],
			'accepted' => [],
		],
		'pensee' => [
			'name' => 'Pensée',
			'aliases' => 'Viola cornuta',
			'family' => 'violaceae',
			'color' => '#6b4a9e',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'names' => ['pensee', 'pensees', 'viola cornuta'],
			'accepted' => ['sauvage'],
		],
		'pois-chiche' => [
			'name' => 'Pois chiche',
			'family' => 'fabaceae',
			'color' => '#c9a566',
			'cycle' => Plant::ANNUAL,
			'organ' => Plant::FRUIT,
			'usages' => ['usageVegetable', 'usageField'],
			'oepp' => 65804,
			'names' => ['pois chiche', 'pois chiches'],
			'accepted' => [],
		],
		'pourpier' => [
			'name' => 'Pourpier',
			'family' => 'portulaceae',
			'color' => '#7da548',
			'cycle' => Plant::ANNUAL,
			'organ' => Plant::LEAF,
			'usages' => ['usageVegetable'],
			'oepp' => 65003,
			'names' => ['pourpier', 'pourpiers'],
			'accepted' => ['d', 'ete'],
		],
		'salsifis' => [
			'name' => 'Salsifis',
			'family' => 'asteraceae',
			'color' => '#b59a6a',
			'cycle' => Plant::ANNUAL,
			'organ' => Plant::ROOT,
			'usages' => ['usageVegetable'],
			'storage' => 12,
			'oepp' => 69001,
			'names' => ['salsifis', 'salsifi'],
			'accepted' => [],
		],
		'scorsonere' => [
			'name' => 'Scorsonère',
			'aliases' => 'Salsifis noir',
			'family' => 'asteraceae',
			'color' => '#4a3a2c',
			'cycle' => Plant::ANNUAL,
			'organ' => Plant::ROOT,
			'usages' => ['usageVegetable'],
			'storage' => 12,
			'oepp' => 69002,
			'names' => ['scorsonere', 'scorsoneres', 'salsifis noir'],
			'accepted' => [],
		],
		'trefle' => [
			'name' => 'Trèfle',
			'family' => 'fabaceae',
			'color' => '#b56a92',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageField'],
			'oepp' => 54502,
			'names' => ['trefle', 'trefles'],
			'accepted' => ['blanc', 'incarnat', 'violet'],
		],
	];

	/*
	 * Les 45 espèces de `migration/2026-12-29-bibliotheque-especes-suite.php`, que des structures ont saisies à la main.
	 * Leurs clés ne changent plus une fois ce script joué, comme celles de `SPECIES`.
	 *
	 * Six n'ont pas de culture au ministère, qui n'en nomme aucune : l'ail des ours, l'amélanche, l'aubépine, la baselle, le
	 * crosne et la tétragone. Le code de l'ail ne vaut pas pour l'ail des ours, ni celui de l'azerolier pour l'aubépine.
	 *
	 * Le coreopsis et l'iris vont aux cultures ornementales : ce sont les noms de genres entiers, dont le ministère ne nomme
	 * qu'une espèce, le coréopsis des teinturiers et l'iris pâle. « Carthame » désigne celui des teinturiers.
	 *
	 * La cataire n'a pas « Nepeta » pour autre nom : il nomme aussi des fleurs qui ne sont pas elle (décidé le 2026-12-29).
	 * « Herbe aux chats » la fait trouver sans lui rattacher une espèce saisie : c'est aussi un nom de la valériane.
	 */
	const SPECIES_MORE = [
		'absinthe' => [
			'name' => 'Absinthe',
			'family' => 'asteraceae',
			'color' => '#9aab8a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'oepp' => 91001,
			'names' => ['absinthe', 'absinthes'],
			'accepted' => [],
		],
		'ageratum' => [
			'name' => 'Ageratum',
			'family' => 'asteraceae',
			'color' => '#8a94d6',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['ageratum', 'ageratums'],
			'accepted' => [],
		],
		'ail-des-ours' => [
			'name' => 'Ail des ours',
			'family' => 'amaryllidaceae',
			'color' => '#5d9a4a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'names' => ['ail des ours'],
			'accepted' => [],
		],
		'allium' => [
			'name' => 'Allium',
			'family' => 'amaryllidaceae',
			'color' => '#9a6fb8',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['allium', 'alliums'],
			'accepted' => [],
		],
		'alstroemere' => [
			'name' => 'Alstroemère',
			'aliases' => 'Alstroemeria',
			'family' => 'alstroemeriaceae',
			'color' => '#e08a5a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['alstroemere', 'alstromere', 'alstroemeria', 'alstroemeres'],
			'accepted' => [],
		],
		'amelanchier' => [
			'name' => 'Amélanche',
			'aliases' => 'Amélanchier',
			'family' => 'rosaceae',
			'color' => '#5a2f5c',
			'cycle' => Plant::PERENNIAL,
			'organ' => Plant::FRUIT,
			'usages' => ['usageSmallFruit'],
			'names' => ['amelanche', 'amelanchier', 'amelanches', 'amelanchiers'],
			'accepted' => [],
		],
		'ammobium' => [
			'name' => 'Ammobium',
			'family' => 'asteraceae',
			'color' => '#c9b85f',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['ammobium', 'ammobiums'],
			'accepted' => [],
		],
		'angelique' => [
			'name' => 'Angélique',
			'family' => 'apiaceae',
			'color' => '#8aa84a',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'oepp' => 91005,
			'names' => ['angelique', 'angeliques'],
			'accepted' => ['officinale'],
		],
		'aster' => [
			'name' => 'Aster',
			'family' => 'asteraceae',
			'color' => '#8f7fc8',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['aster', 'asters'],
			'accepted' => [],
		],
		'aubepine' => [
			'name' => 'Aubépine',
			'family' => 'rosaceae',
			'color' => '#b8322f',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'names' => ['aubepine', 'aubepines'],
			'accepted' => [],
		],
		'baselle' => [
			'name' => 'Baselle',
			'aliases' => 'Épinard de Malabar',
			'family' => 'basellaceae',
			'color' => '#3f7f45',
			'cycle' => Plant::ANNUAL,
			'organ' => Plant::LEAF,
			'usages' => ['usageVegetable'],
			'names' => ['baselle', 'baselles', 'epinard de malabar'],
			'accepted' => [],
		],
		'briza' => [
			'name' => 'Amourette',
			'aliases' => 'Briza',
			'family' => 'poaceae',
			'color' => '#b0a56a',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['amourette', 'briza', 'amourettes'],
			'accepted' => ['maxima'],
		],
		'carthame' => [
			'name' => 'Carthame',
			'aliases' => 'Carthamus',
			'family' => 'asteraceae',
			'color' => '#e8761c',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 91055,
			'names' => ['carthame', 'carthamus', 'carthames'],
			'accepted' => [],
		],
		'cataire' => [
			'name' => 'Cataire',
			'aliases' => 'Chataire, Herbe aux chats',
			'family' => 'lamiaceae',
			'color' => '#8f8fc8',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower', 'usageAromatic'],
			'oepp' => 91057,
			'names' => ['cataire', 'chataire', 'cataires'],
			'accepted' => [],
		],
		'citronnelle' => [
			'name' => 'Citronnelle',
			'aliases' => 'Citronnelle de Madagascar',
			'family' => 'poaceae',
			'color' => '#8fae4a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'oepp' => 91063,
			'names' => ['citronnelle', 'citronelle', 'citronnelles'],
			'accepted' => ['de', 'madagascar'],
		],
		'clarkia' => [
			'name' => 'Clarkia',
			'aliases' => 'Godetia',
			'family' => 'onagraceae',
			'color' => '#dd7f9f',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['clarkia', 'godetia', 'clarkias', 'godetias'],
			'accepted' => [],
		],
		'coreopsis' => [
			'name' => 'Coreopsis',
			'family' => 'asteraceae',
			'color' => '#e0a11c',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['coreopsis'],
			'accepted' => [],
		],
		'crosne' => [
			'name' => 'Crosne',
			'aliases' => 'Crosne du Japon',
			'family' => 'lamiaceae',
			'color' => '#c9b58a',
			'cycle' => Plant::ANNUAL,
			'organ' => Plant::ROOT,
			'usages' => ['usageVegetable'],
			'storage' => 1,
			'names' => ['crosne', 'crosnes'],
			'accepted' => ['du', 'japon'],
		],
		'cynoglosse' => [
			'name' => 'Cynoglosse',
			'aliases' => 'Cynoglossum, Myosotis chinois',
			'family' => 'boraginaceae',
			'color' => '#4f7fd0',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['cynoglosse', 'cynoglossum', 'cynoglosses', 'myosotis chinois'],
			'accepted' => [],
		],
		'eryngium' => [
			'name' => 'Panicaut',
			'aliases' => 'Eryngium',
			'family' => 'apiaceae',
			'color' => '#5f86b0',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['panicaut', 'eryngium', 'panicauts'],
			'accepted' => [],
		],
		'freesia' => [
			'name' => 'Freesia',
			'family' => 'iridaceae',
			'color' => '#e3b83a',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['freesia', 'freesias'],
			'accepted' => [],
		],
		'gaillarde' => [
			'name' => 'Gaillarde',
			'family' => 'asteraceae',
			'color' => '#d9642a',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['gaillarde', 'gaillardes'],
			'accepted' => [],
		],
		'geranium' => [
			'name' => 'Géranium',
			'family' => 'geraniaceae',
			'color' => '#d0486f',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['geranium', 'geraniums'],
			'accepted' => [],
		],
		'geranium-rosat' => [
			'name' => 'Géranium rosat',
			'aliases' => 'Géranium odorant',
			'family' => 'geraniaceae',
			'color' => '#c98fb0',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'oepp' => 91086,
			'names' => ['geranium rosat', 'geranium rosa', 'geranium odorant', 'geraniums rosats'],
			'accepted' => [],
		],
		'houblon' => [
			'name' => 'Houblon',
			'family' => 'cannabaceae',
			'color' => '#9fb84a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic', 'usageField'],
			'oepp' => 53501,
			'names' => ['houblon', 'houblons'],
			'accepted' => [],
		],
		'iris' => [
			'name' => 'Iris',
			'family' => 'iridaceae',
			'color' => '#5f55b0',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['iris'],
			'accepted' => [],
		],
		'julienne-des-dames' => [
			'name' => 'Julienne des dames',
			'aliases' => 'Hesperis',
			'family' => 'brassicaceae',
			'color' => '#b48fd0',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['julienne des dames', 'hesperis'],
			'accepted' => [],
		],
		'lagurus' => [
			'name' => 'Lagurus',
			'aliases' => 'Queue de lièvre',
			'family' => 'poaceae',
			'color' => '#c9bd96',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['lagurus', 'queue de lievre', 'queues de lievre'],
			'accepted' => ['ovatus'],
		],
		'laurier' => [
			'name' => 'Laurier',
			'aliases' => 'Laurier sauce',
			'family' => 'lauraceae',
			'color' => '#3f6b3a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'oepp' => 91099,
			'names' => ['laurier', 'lauriers'],
			'accepted' => ['sauce'],
		],
		'lavatere' => [
			'name' => 'Lavatère',
			'family' => 'malvaceae',
			'color' => '#dd7fa5',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['lavatere', 'lavateres'],
			'accepted' => [],
		],
		'lentille' => [
			'name' => 'Lentille',
			'family' => 'fabaceae',
			'color' => '#8a7a45',
			'cycle' => Plant::ANNUAL,
			'organ' => Plant::FRUIT,
			'usages' => ['usageVegetable', 'usageField'],
			'oepp' => 65805,
			'names' => ['lentille', 'lentilles'],
			'accepted' => [],
		],
		'lys' => [
			'name' => 'Lys',
			'aliases' => 'Lis',
			'family' => 'liliaceae',
			'color' => '#e59a5a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['lys', 'lis'],
			'accepted' => [],
		],
		'melilot' => [
			'name' => 'Mélilot',
			'family' => 'fabaceae',
			'color' => '#d9bf2c',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageAromatic', 'usageField'],
			'oepp' => 91108,
			'names' => ['melilot', 'melilots'],
			'accepted' => [],
		],
		'monnaie-du-pape' => [
			'name' => 'Monnaie du pape',
			'aliases' => 'Lunaire',
			'family' => 'brassicaceae',
			'color' => '#a9a48f',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['monnaie du pape', 'lunaire', 'lunaria'],
			'accepted' => [],
		],
		'myosotis' => [
			'name' => 'Myosotis',
			'family' => 'boraginaceae',
			'color' => '#6fa3dc',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['myosotis'],
			'accepted' => [],
		],
		'ortie' => [
			'name' => 'Ortie',
			'family' => 'urticaceae',
			'color' => '#4f7a3a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'oepp' => 91131,
			'names' => ['ortie', 'orties'],
			'accepted' => [],
		],
		'persil-tubereux' => [
			'name' => 'Persil tubéreux',
			'aliases' => 'Persil à grosse racine, Persil racine',
			'family' => 'apiaceae',
			'color' => '#cdbb8d',
			'cycle' => Plant::ANNUAL,
			'organ' => Plant::ROOT,
			'usages' => ['usageVegetable'],
			'storage' => 12,
			'oepp' => 62005,
			'names' => ['persil tubereux', 'persil a grosse racine', 'persil racine', 'persils tubereux'],
			'accepted' => [],
		],
		'reine-des-pres' => [
			'name' => 'Reine des prés',
			'family' => 'rosaceae',
			'color' => '#bfb48c',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'oepp' => 91010,
			'names' => ['reine des pres', 'reines des pres'],
			'accepted' => [],
		],
		'rose-tremiere' => [
			'name' => 'Rose trémière',
			'aliases' => 'Alcea',
			'family' => 'malvaceae',
			'color' => '#c65a86',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageFlower', 'usageAromatic'],
			'oepp' => 72001,
			'names' => ['rose tremiere', 'alcea', 'roses tremieres'],
			'accepted' => [],
		],
		'sedum' => [
			'name' => 'Sedum',
			'aliases' => 'Orpin',
			'family' => 'crassulaceae',
			'color' => '#c4708a',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower'],
			'oepp' => 72001,
			'names' => ['sedum', 'orpin', 'sedums'],
			'accepted' => [],
		],
		'tabac' => [
			'name' => 'Tabac',
			'family' => 'solanaceae',
			'color' => '#8a9a4a',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageField'],
			'oepp' => 58501,
			'names' => ['tabac', 'tabacs'],
			'accepted' => [],
		],
		'tanaisie' => [
			'name' => 'Tanaisie',
			'family' => 'asteraceae',
			'color' => '#dcb51c',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageFlower', 'usageAromatic'],
			'oepp' => 91033,
			'names' => ['tanaisie', 'tanaisies'],
			'accepted' => [],
		],
		'tetragone' => [
			'name' => 'Tétragone',
			'aliases' => 'Tétragone cornue',
			'family' => 'aizoaceae',
			'color' => '#4f8a4f',
			'cycle' => Plant::ANNUAL,
			'organ' => Plant::LEAF,
			'usages' => ['usageVegetable'],
			'names' => ['tetragone', 'tetragones'],
			'accepted' => ['cornue'],
		],
		'valeriane' => [
			'name' => 'Valériane',
			'family' => 'valerianaceae',
			'color' => '#c9a3bd',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'oepp' => 91036,
			'names' => ['valeriane', 'valerianes'],
			'accepted' => ['officinale'],
		],
		'verveine-citronnee' => [
			'name' => 'Verveine citronnée',
			'aliases' => 'Verveine odorante, Verveine citronnelle',
			'family' => 'verbenaceae',
			'color' => '#8fb03f',
			'cycle' => Plant::PERENNIAL,
			'organ' => NULL,
			'usages' => ['usageAromatic'],
			'oepp' => 91039,
			'names' => ['verveine citronnee', 'verveine odorante', 'verveine citronnelle', 'verveines citronnees'],
			'accepted' => [],
		],
	];

	/**
	 * Les fruits de `migration/2026-11-30-bibliotheque-fruits.php`, au format de la fournée : onze arbres
	 * fruitiers, dont on mange le fruit.
	 */
	public static function getFruits(): array {

		return array_map(fn(array $plant) => $plant + [
			'cycle' => Plant::PERENNIAL,
			'organ' => Plant::FRUIT,
			'usages' => ['usageFruit'],
		], self::FRUITS);

	}

	/**
	 * Les espèces des trois fournées du 2026-12-27, du 2026-12-28 et du 2026-12-29. Un nom saisi se compare à toutes à la
	 * fois : celui qui en porte deux ne se tranche pas, qu'elles soient ou non de la même fournée.
	 */
	public static function getSpecies(): array {
		return self::SPECIES + self::SPECIES_ILLUSTRATED + self::SPECIES_MORE;
	}

	/**
	 * Les familles qui manquent au référentiel, indexées par fqn, chacune avec son `name`. Rend l'état de chacune :
	 * `existing`, `created`, ou `missing` sans `$write`.
	 */
	public static function createFamilies(array $families, bool $write): array {

		$states = [];

		foreach($families as $fqn => $family) {

			if(\reference\PlantFamily::model()->whereFqn($fqn)->exists()) {
				$states[$fqn] = 'existing';
				continue;
			}

			if($write === FALSE) {
				$states[$fqn] = 'missing';
				continue;
			}

			// build() validerait une saisie, et le référentiel n'en a aucune : ces valeurs sont écrites par OTF.
			\reference\PlantFamilyLib::create(new \reference\PlantFamily([
				'name' => $family['name'],
				'fqn' => $fqn,
			]));

			$states[$fqn] = 'created';

		}

		return $states;

	}

	/**
	 * Les espèces de la fournée dans le référentiel. Chacune reçoit son modèle sous `ePlant`, vide sans `$write`
	 * quand il reste à créer, et l'état de sa création sous `state`.
	 *
	 * Les familles sont botaniques : une famille absente est une faute de frappe dans la fournée, ou une famille
	 * que `createFamilies()` n'a pas encore créée.
	 */
	public static function createPlants(array $plants, bool $write): array {

		// Toutes les familles avant la première espèce : une faute de frappe arrête la fournée entière, pas sa fin.
		$cPlantFamily = new \Collection();

		foreach(array_unique(array_column($plants, 'family')) as $familyFqn) {

			// Un script de migration/ passe par ici sur une base en retard, à qui une colonne que le module déclare peut
			// manquer : la famille ne lit que ce qu'elle nomme.
			$ePlantFamily = \reference\PlantFamilyLib::getByFqn($familyFqn, ['id']);

			if($ePlantFamily->empty() and $write) {
				throw new \Exception('Famille '.$familyFqn.' introuvable');
			}

			$cPlantFamily[$familyFqn] = $ePlantFamily;

		}

		foreach($plants as $fqn => $plant) {

			$ePlantFamily = $cPlantFamily[$plant['family']];

			$ePlantReference = \reference\Plant::model()
				->select(['id', 'family'])
				->whereFqn($fqn)
				->get();

			if($ePlantReference->exists()) {
				$plants[$fqn]['state'] = 'existing';
			} else if($write === FALSE) {
				// Le modèle à créer, sans id : le rattachement simulé lit sa famille.
				$ePlantReference = new \reference\Plant(['family' => $ePlantFamily]);
				$plants[$fqn]['state'] = 'missing';
			} else {

				// build() validerait une saisie, et le référentiel n'en a aucune : ces valeurs sont écrites par OTF.
				$ePlantReference = new \reference\Plant([
					'name' => $plant['name'],
					'fqn' => $fqn,
					'cycle' => $plant['cycle'],
					'organ' => $plant['organ'],
					'color' => $plant['color'],
					'family' => $ePlantFamily,
					'aliases' => $plant['aliases'] ?? NULL,
					'storage' => $plant['storage'] ?? 0,
					'oepp' => $plant['oepp'] ?? NULL,
					...array_fill_keys(self::USAGES, FALSE),
					...array_fill_keys($plant['usages'], TRUE)
				]);

				self::insertReference($ePlantReference);

				$plants[$fqn]['state'] = 'created';

			}

			$plants[$fqn]['ePlant'] = $ePlantReference;

		}

		return $plants;

	}

	/**
	 * Écrit l'espèce au référentiel et lui donne son id. En SQL, comme `copy()` : un script de `migration/` passe par ici sur
	 * une base en retard, et l'ORM écrirait aussi les colonnes qu'un script suivant y pose.
	 */
	private static function insertReference(\reference\Plant $ePlantReference): void {

		$mPlantReference = \reference\Plant::model();

		$values = $ePlantReference->getArrayCopy() + [
			'tagsAccepted' => [],
			'criteria' => [],
			'createdAt' => new \Sql('CURDATE()'),
		];

		if(self::hasColumn($mPlantReference, 'oepp') === FALSE) {
			unset($values['oepp']);
		}

		if(self::hasColumn($mPlantReference, 'productions')) {
			$values['productions'] = PlantLib::getProductionIds(new Plant($ePlantReference->extracts(self::USAGES)));
		}

		\data\SchemaLib::exec(
			'INSERT INTO `'.$mPlantReference->getDatabase().'`.`'.$mPlantReference->getTable().'` (`'.implode('`, `', array_keys($values)).'`)'
			.' VALUES ('.implode(', ', array_map(fn(string $property, mixed $value) => $mPlantReference->format($mPlantReference->encode($property, $value)), array_keys($values), $values)).')'
		);

		$ePlantReference['id'] = $mPlantReference
			->select(['id'])
			->whereFqn($ePlantReference['fqn'])
			->get()['id'];

	}

	/** Une base en retard ne porte pas toutes les colonnes que le module déclare. */
	private static function hasColumn(\ModuleModel $model, string $column): bool {
		return \data\SchemaLib::hasColumn($model->getDatabase(), $model->getTable(), $column);
	}

	/**
	 * Les structures qui reçoivent une fournée : celles qui sont installées, hors du décor des tests et des fermes de
	 * démonstration. Une structure dont la base ne porte pas d'espèces n'a rien à rattacher ni à
	 * compléter, et la lire échouerait.
	 */
	public static function getStructures(): \Collection {

		return \structure\Structure::model()
			->select(['id'])
			->whereId('NOT IN', \structure\StructureLib::getNotInstalledSql())
			->sort(['id' => SORT_ASC])
			->getCollection()
			->find(function(\structure\Structure $eStructure) {
				$base = \structure\StructureSetting::getDatabaseName($eStructure);
				return (\data\SchemaLib::hasDatabase($base) and \data\SchemaLib::hasTable($base, Plant::model()->getTable()));
			});

	}

	/**
	 * L'espèce du référentiel que désigne à lui seul un nom entier : par `NAMES`, sinon par les `names` des fournées. Vide
	 * quand il n'en désigne aucune, ou quand le référentiel n'a pas encore l'espèce.
	 *
	 * Ni `accepted` ni `aliases` n'y suffisent. Le premier laisse passer des sortes, « Trèfle incarnat ». Les seconds servent à
	 * chercher une espèce et à la lire : « Chou pommé » est un autre nom du chou blanc, et des structures y rangent un chou
	 * rouge.
	 */
	public static function getByName(string $name): \reference\Plant {

		$complete = toFqn($name, ' ');
		$fqn = self::NAMES[$complete] ?? self::findNamed($complete, self::getSpecies() + self::getFruits());

		if($fqn === NULL) {
			return new \reference\Plant();
		}

		return \reference\Plant::model()
			->select(['id', 'fqn', 'family'])
			->whereFqn($fqn)
			->get();

	}

	/**
	 * L'espèce de la structure renvoie à celle du référentiel et en prend la famille quand elle n'en a pas. Rien n'est écrit :
	 * rend les propriétés posées. Son `fqn` reste vide, il ne va qu'à la copie du référentiel.
	 */
	public static function setReference(Plant $e, \reference\Plant $ePlantReference): array {

		$e->expects(['family']);

		$e['reference'] = $ePlantReference;

		if($e['family']->notEmpty() or $ePlantReference['family']->empty()) {
			return ['reference'];
		}

		$e['family'] = $ePlantReference['family'];

		return ['reference', 'family'];

	}

	/** Le fqn de l'espèce de la fournée dont `$complete`, un nom entier en minuscules et sans accents, est un des `names`. */
	private static function findNamed(string $complete, array $plants): ?string {
		return array_find_key($plants, fn(array $plant) => in_array($complete, $plant['names'], TRUE));
	}

	/**
	 * L'espèce de la fournée qu'un nom saisi désigne : son fqn, NULL quand le nom n'en nomme aucune, ou la raison
	 * pour laquelle on renonce, sous `blocked`.
	 */
	public static function match(string $name, array $plants): array {

		$complete = toFqn($name, ' ');

		$fqnNamed = self::findNamed($complete, $plants);

		if($fqnNamed !== NULL) {
			return ['fqn' => $fqnNamed, 'blocked' => NULL];
		}

		$words = explode(' ', $complete);

		$found = [];

		foreach($plants as $fqn => $plant) {

			if(array_intersect($words, $plant['names']) !== []) {
				$found[] = $fqn;
			}

		}

		if($found === []) {
			return ['fqn' => NULL, 'blocked' => NULL];
		}

		if(count($found) > 1) {
			return ['fqn' => NULL, 'blocked' => implode(' + ', $found)];
		}

		$fqn = $found[0];
		$unknown = array_diff($words, $plants[$fqn]['names'], $plants[$fqn]['accepted']);

		if($unknown !== []) {
			return ['fqn' => NULL, 'blocked' => implode(', ', $unknown)];
		}

		return ['fqn' => $fqn, 'blocked' => NULL];

	}

	/**
	 * Le rattachement puis la copie, structure par structure, d'une fournée passée par `createPlants()`. `$names` ajoute
	 * des noms entiers qui désignent une espèce déjà au référentiel (`NAMES`).
	 */
	public static function spread(array $plants, \Collection $cStructure, bool $write, array $names = []): array {

		$report = self::getReportEmpty($plants);

		\structure\StructureLib::runByStructures($cStructure, function(\structure\Structure $eStructure) use($plants, $names, $write, &$report) {
			$report = self::spreadByStructure($eStructure, $plants, $write, $names, $report);
		});

		return $report;

	}

	/**
	 * Le rattachement, la copie, puis les lignes de paniers d'une seule structure, dont la base est ouverte, en une
	 * transaction. Ajoute au compte rendu `$report` ce qui est fait, ou ce qui le serait sans `$write`, et le rend.
	 *
	 * Le référentiel se lit ici, à l'état où il est : une espèce qu'il n'a pas ne se rattache ni ne se copie. Sans
	 * `$write`, celle que `createPlants()` reste à créer se simule sur ce que la fournée en dit.
	 */
	public static function spreadByStructure(\structure\Structure $eStructure, array $plants, bool $write, array $names = [], array $report = []): array {

		$report += self::getReportEmpty($plants);

		$references = self::getReferences($plants, $names, $write);
		$plants = array_intersect_key($plants, $references);

		if($references === []) {
			return $report;
		}

		if($write === FALSE) {
			self::apply($eStructure, $plants, $names, $references, FALSE, $report);
			return $report;
		}

		Plant::model()->beginTransaction();

		try {
			self::apply($eStructure, $plants, $names, $references, TRUE, $report);
		} catch(\Throwable $e) {
			Plant::model()->rollBack();
			throw $e;
		}

		Plant::model()->commit();

		return $report;

	}

	private static function apply(\structure\Structure $eStructure, array $plants, array $names, array $references, bool $write, array &$report): void {

		$plantIds = self::attach($eStructure, $plants, $names, $references, $write, $report);

		self::fillFamilies($eStructure, $write, $report);

		self::copy($eStructure, $plants, $plantIds, $write, $report);

		// Ce que la copie a doublé avant que le rattachement ne passe devant elle : une copie du référentiel posée
		// à côté de l'espèce que la structure avait déjà saisie. Rien n'est supprimé, la copie peut avoir servi
		// depuis, et c'est une décision, pas une migration.
		$cPlantDouble = Plant::model()
			->select(['fqn', 'names' => new \Sql('GROUP_CONCAT(name SEPARATOR " | ")')])
			->whereStructure($eStructure)
			->whereFqn('IN', array_keys($plants))
			->group(['fqn'])
			->having(new \Sql('COUNT(*) > 1'))
			->getCollection();

		foreach($cPlantDouble as $ePlantDouble) {
			$report['doubles'][] = 'structure '.$eStructure['id'].', '.$ePlantDouble['fqn'].', '.$ePlantDouble['names'];
		}

		// Une base en création n'a pas encore ses tables de paniers
		if(\data\SchemaLib::hasTable(Plant::model()->getDatabase(), \toolbox\CompositionSpecies::model()->getTable()) === FALSE) {
			return;
		}

		$moved = $write ?
			\toolbox\CompositionSpeciesLib::moveToReference($eStructure) :
			\toolbox\CompositionSpeciesLib::getToMove($eStructure, array_merge(...array_values($plantIds)));

		foreach($moved as $speciesId => $before) {
			$report['details'][] = 'structure '.$eStructure['id'].', ligne de paniers '.$speciesId.', espèce '.$before['plant'].', nom '.($before['name'] ?? 'NULL').', fréquence '.($before['frequency'] ?? 'NULL');
		}

	}

	/**
	 * Les espèces du référentiel que la fournée et `$names` désignent, par fqn. Une base en retard peut ne pas porter une
	 * colonne que le module déclare : la lecture ne nomme que celles que le rattachement emploie.
	 */
	private static function getReferences(array $plants, array $names, bool $write): array {

		$fqns = array_values(array_unique([...array_keys($plants), ...array_values($names)]));

		$references = [];

		foreach(\reference\Plant::model()
			->select(['id', 'fqn', 'name', 'aliases', 'family', 'color', 'organ', ...self::USAGES])
			->whereFqn('IN', $fqns)
			->getCollection() as $ePlantReference) {
			$references[$ePlantReference['fqn']] = $ePlantReference;
		}

		if($write) {
			return $references;
		}

		foreach($plants as $fqn => $plant) {

			if(array_key_exists($fqn, $references) or array_key_exists('ePlant', $plant) === FALSE) {
				continue;
			}

			$references[$fqn] = new \reference\Plant([
				'fqn' => $fqn,
				'name' => $plant['name'],
				'aliases' => $plant['aliases'] ?? NULL,
				'family' => $plant['ePlant']['family'],
				'color' => $plant['color'],
				'organ' => $plant['organ'],
				...array_fill_keys(self::USAGES, FALSE),
				...array_fill_keys($plant['usages'], TRUE),
			]);

		}

		return $references;

	}

	/**
	 * Rattache au référentiel les espèces que la structure a saisies à la main, et rend leurs ids par fqn de l'espèce
	 * du référentiel.
	 *
	 * Une seule espèce de la structure porte le `fqn` : la copie du référentiel si elle l'a, sinon, parmi celles qu'un nom
	 * y rattache, celle en activité, puis celle du nom exact, puis la plus ancienne. Les autres n'en reçoivent que la
	 * `reference`, et la famille si elles n'en ont pas, et gardent tout ce que la structure y a mis. Rien ne fusionne.
	 */
	private static function attach(\structure\Structure $eStructure, array $plants, array $names, array $references, bool $write, array &$report): array {

		// Une espèce créée à la main n'a ni fqn ni référence : c'est tout ce qui la distingue d'une copie du référentiel.
		$cPlantStructure = Plant::model()
			->select(['id', 'name', 'aliases', 'structure', 'family', 'color', 'organ', 'vignette', 'status', ...self::USAGES])
			->whereStructure($eStructure)
			->whereFqn(NULL)
			->whereReference(NULL)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$report['examined'] += $cPlantStructure->count();

		$candidates = [];
		$plantIds = [];

		foreach($cPlantStructure as $ePlantStructure) {

			$fqnNamed = $names[toFqn($ePlantStructure['name'], ' ')] ?? NULL;

			if($fqnNamed !== NULL) {

				if(array_key_exists($fqnNamed, $references)) {
					self::attachSecond($ePlantStructure, $references[$fqnNamed], $write, $report);
					$plantIds[$fqnNamed][] = $ePlantStructure['id'];
				}

				continue;

			}

			$match = self::match($ePlantStructure['name'], $plants);

			if($match['blocked'] !== NULL) {
				$report['blocked'][$ePlantStructure['name']] = $match['blocked'];
			}

			if($match['fqn'] !== NULL) {
				$candidates[$match['fqn']][] = $ePlantStructure;
			}

		}

		if($candidates === []) {
			return $plantIds;
		}

		$fqnsCarried = Plant::model()
			->whereStructure($eStructure)
			->whereFqn('IN', array_keys($candidates))
			->getColumn('fqn');

		foreach($candidates as $fqn => $plantsStructure) {

			$ePlantReference = $references[$fqn];
			$nameReference = toFqn($ePlantReference['name']);

			usort($plantsStructure, fn(Plant $ePlant1, Plant $ePlant2) => [
				$ePlant1['status'] !== Plant::ACTIVE, toFqn($ePlant1['name']) !== $nameReference, $ePlant1['id']
			] <=> [
				$ePlant2['status'] !== Plant::ACTIVE, toFqn($ePlant2['name']) !== $nameReference, $ePlant2['id']
			]);

			foreach($plantsStructure as $position => $ePlantStructure) {

				if($position === 0 and in_array($fqn, $fqnsCarried, TRUE) === FALSE) {
					self::attachCarrier($ePlantStructure, $ePlantReference, $write, $report);
				} else {
					self::attachSecond($ePlantStructure, $ePlantReference, $write, $report);
				}

				$plantIds[$fqn][] = $ePlantStructure['id'];

			}

		}

		return $plantIds;

	}

	/**
	 * L'espèce de la structure devient sa copie de celle du référentiel. La famille est un fait botanique, celle du
	 * référentiel remplace la saisie (décidé le 2026-12-27). Les usages, l'organe et la couleur ne se remplissent que s'ils
	 * sont vides, les autres noms s'ajoutent, et tout le reste appartient à la structure.
	 */
	private static function attachCarrier(Plant $ePlantStructure, \reference\Plant $ePlantReference, bool $write, array &$report): void {

		$values = [];

		if($ePlantReference['family']->notEmpty() and $ePlantReference['family']->is($ePlantStructure['family']) === FALSE) {
			$values['family'] = $ePlantReference['family'];
		}

		$usages = [];

		if(array_filter($ePlantStructure->extracts(self::USAGES)) === []) {
			$usages = array_filter($ePlantReference->extracts(self::USAGES));
			$values += $usages;
		}

		if($ePlantStructure['organ'] === NULL and $ePlantReference['organ'] !== NULL) {
			$values['organ'] = $ePlantReference['organ'];
		}

		if($ePlantStructure['color'] === self::COLOR_DEFAULT and $ePlantReference['color'] !== self::COLOR_DEFAULT) {
			$values['color'] = $ePlantReference['color'];
		}

		$aliases = self::getAliases($ePlantStructure, $ePlantReference);

		if($aliases !== $ePlantStructure['aliases']) {
			$values['aliases'] = $aliases;
		}

		// La seule trace de l'état d'avant, que rien d'autre ne garde
		$before = array_map(function(mixed $value): string {

			if($value instanceof \Element) {
				return $value->empty() ? 'NULL' : (string)$value['id'];
			}

			return ($value === NULL) ? 'NULL' : (string)(is_bool($value) ? (int)$value : $value);

		}, $ePlantStructure->extracts(array_keys($values)));

		$report['details'][] = 'structure '.$ePlantStructure['structure']['id'].', espèce '.$ePlantStructure['id'].' « '.$ePlantStructure['name'].' » porte '.$ePlantReference['fqn']
			.($before === [] ? '' : ', avant : '.implode(', ', array_map(fn(string $property, string $value) => $property.' '.$value, array_keys($before), $before)))
			.($ePlantStructure['vignette'] === NULL ? '' : ', photo gardée');

		self::count($ePlantStructure, $ePlantReference, $report);

		if($write === FALSE) {
			return;
		}

		$values += ['fqn' => $ePlantReference['fqn'], 'reference' => $ePlantReference];

		// build() validerait une saisie, et il n'y en a aucune : ces valeurs viennent du référentiel, écrit par OTF.
		$ePlantStructure->merge($values);

		// Les ateliers suivent les usages : une espèce qui garde les siens garde sa liste
		if($usages !== [] and self::hasColumn(Plant::model(), 'productions')) {
			$values['productions'] = $ePlantStructure['productions'] = PlantLib::getProductionIds($ePlantStructure);
		}

		PlantLib::update($ePlantStructure, array_keys($values));

	}

	/**
	 * Une seconde espèce de la structure pour la même espèce du référentiel : elle y renvoie, en prend la famille si elle n'en
	 * a pas, et garde tout le reste.
	 */
	private static function attachSecond(Plant $ePlantStructure, \reference\Plant $ePlantReference, bool $write, array &$report): void {

		$properties = self::setReference($ePlantStructure, $ePlantReference);

		$report['details'][] = 'structure '.$ePlantStructure['structure']['id'].', espèce '.$ePlantStructure['id'].' « '.$ePlantStructure['name'].' » renvoie à '.$ePlantReference['fqn']
			.(in_array('family', $properties, TRUE) ? ', avant : family NULL' : '');

		self::count($ePlantStructure, $ePlantReference, $report);

		if($write) {
			PlantLib::update($ePlantStructure, $properties);
		}

	}

	/** Les espèces qui renvoyaient déjà au référentiel, sans en porter le `fqn` ni aucune famille, en prennent la famille. */
	private static function fillFamilies(\structure\Structure $eStructure, bool $write, array &$report): void {

		$cPlant = Plant::model()
			->select(['id', 'name', 'structure', 'family', 'reference' => ['fqn', 'family']])
			->whereStructure($eStructure)
			->whereFqn(NULL)
			->whereReference('!=', NULL)
			->whereFamily(NULL)
			->sort(['id' => SORT_ASC])
			->getCollection();

		foreach($cPlant as $ePlant) {

			// Le référentiel peut avoir perdu l'espèce, ou ne pas lui connaitre de famille
			if($ePlant['reference']->offsetExists('family') === FALSE or self::setReference($ePlant, $ePlant['reference']) === ['reference']) {
				continue;
			}

			$report['details'][] = 'structure '.$eStructure['id'].', espèce '.$ePlant['id'].' « '.$ePlant['name'].' » prend la famille de '.$ePlant['reference']['fqn'].', avant : family NULL';

			if($write) {
				PlantLib::update($ePlant, ['family']);
			}

		}

	}

	/**
	 * Les copies des espèces `$fqns` chez la structure reçoivent les autres noms que le référentiel a gagnés depuis : c'est dans
	 * sa copie que la structure cherche. Aucun nom n'est retiré.
	 */
	public static function fillAliases(\structure\Structure $eStructure, array $fqns): void {

		$cPlantReference = \reference\Plant::model()
			->select(['fqn', 'name', 'aliases'])
			->whereFqn('IN', $fqns)
			->whereAliases('!=', NULL)
			->getCollection(index: 'fqn');

		if($cPlantReference->empty()) {
			return;
		}

		$cPlant = Plant::model()
			->select(['id', 'structure', 'fqn', 'name', 'aliases'])
			->whereStructure($eStructure)
			->whereFqn('IN', array_keys($cPlantReference->getArrayCopy()))
			->getCollection();

		foreach($cPlant as $ePlant) {

			$aliases = self::getAliases($ePlant, $cPlantReference[$ePlant['fqn']]);

			if($aliases !== $ePlant['aliases']) {
				$ePlant['aliases'] = $aliases;
				PlantLib::update($ePlant, ['aliases']);
			}

		}

	}

	private static function count(Plant $ePlantStructure, \reference\Plant $ePlantReference, array &$report): void {

		$report['attached'][$ePlantReference['fqn']][$ePlantStructure['name']] ??= 0;
		$report['attached'][$ePlantReference['fqn']][$ePlantStructure['name']]++;

	}

	/**
	 * Les autres noms de l'espèce de la structure, suivis du nom de celle du référentiel et de ses autres noms, sans le
	 * sien ni un nom déjà là. « Oeillet » et « Œillet » restent deux noms : la recherche ne lit pas la ligature comme deux
	 * lettres.
	 */
	private static function getAliases(Plant $ePlantStructure, \reference\Plant $ePlantReference): ?string {

		[, $aliasesMax] = Plant::model()->getPropertyRange('aliases');

		$aliases = $ePlantStructure['aliases'];
		$known = array_map(mb_strtolower(...), [$ePlantStructure['name'], ...self::splitAliases($aliases)]);

		foreach([$ePlantReference['name'], ...self::splitAliases($ePlantReference['aliases'])] as $alias) {

			$aliasesNew = (($aliases ?? '') === '') ? $alias : $aliases.', '.$alias;

			if(in_array(mb_strtolower($alias), $known, TRUE) or mb_strlen($aliasesNew) > $aliasesMax) {
				continue;
			}

			$aliases = $aliasesNew;
			$known[] = mb_strtolower($alias);

		}

		return $aliases;

	}

	private static function splitAliases(?string $aliases): array {
		return array_values(array_filter(array_map(trim(...), explode(',', $aliases ?? '')), fn(string $alias) => $alias !== ''));
	}

	/**
	 * Copie la fournée dans une structure qui a reçu le référentiel, sauf les espèces qu'elle porte déjà, par leur fqn
	 * ou par leur nom, que (structure, name) refuse de doubler. Une structure qui a reçu le référentiel se reconnaît à une
	 * espèce qu'il a donnée à toutes. `$plantIds` sont les espèces que la structure vient de rattacher, par fqn.
	 *
	 * La copie est celle de `PlantLib::duplicateForStructure()`. `INSERT IGNORE` couvre une copie concurrente.
	 */
	private static function copy(\structure\Structure $eStructure, array $plants, array $plantIds, bool $write, array &$report): void {

		$isServed = Plant::model()
			->whereStructure($eStructure)
			->whereFqn('carotte')
			->exists();

		if($isServed === FALSE) {
			return;
		}

		$report['served']++;

		$cPlantStructure = Plant::model()
			->select(['fqn', 'name'])
			->whereStructure($eStructure)
			->or(
				fn() => $this->whereFqn('IN', array_keys($plants)),
				fn() => $this->whereName('IN', array_column($plants, 'name'))
			)
			->getCollection();

		$fqnsCarried = $cPlantStructure->getColumn('fqn');
		$namesTaken = array_map(toFqn(...), $cPlantStructure->getColumn('name'));

		$fqns = [];

		foreach($plants as $fqn => $plant) {

			if(
				array_key_exists($fqn, $plantIds) or
				in_array($fqn, $fqnsCarried, TRUE) or
				in_array(toFqn($plant['name']), $namesTaken, TRUE)
			) {
				$report['existing'][$fqn]++;
			} else {
				$report['created'][$fqn]++;
				$fqns[] = $fqn;
			}

		}

		if($write === FALSE or $fqns === []) {
			return;
		}

		$columns = 'name, fqn, aliases, color, family, cycle, organ, '.implode(', ', self::USAGES).', status';

		// Posée sur `plant` et sur `referencePlant` par deux migrations que rien n'ordonne
		$hasProductions = self::hasColumn(Plant::model(), 'productions');

		if($hasProductions and self::hasColumn(\reference\Plant::model(), 'productions')) {
			$columns .= ', productions';
		}

		// En SQL, comme une migration : l'ORM écrirait toutes les colonnes que le module déclare, et une base en retard
		// peut ne pas les porter toutes. La requête lit la base commune, où le référentiel n'a aucune donnée de structure
		\data\SchemaLib::exec(
			'INSERT IGNORE INTO `'.Plant::model()->getDatabase().'`.`'.Plant::model()->getTable().'` ('.$columns.', reference, structure, tagsAccepted, criteria, createdAt)'
			.' SELECT '.$columns.', id, '.(int)$eStructure['id'].', \'[]\', \'[]\', CURDATE()'
			.' FROM `'.\reference\Plant::model()->getDatabase().'`.`'.\reference\Plant::model()->getTable().'`'
			.' WHERE fqn IN ('.implode(', ', array_map(Plant::model()->pdo()->api->quote(...), $fqns)).')'
			.' ORDER BY id'
		);

		if($hasProductions) {
			self::translateCopied($eStructure, $fqns);
		}

	}

	/**
	 * Les espèces copiées sans la liste de leurs ateliers la reçoivent de leurs usages : celle du référentiel peut manquer ou
	 * être restée à NULL.
	 */
	private static function translateCopied(\structure\Structure $eStructure, array $fqns): void {

		$cPlant = Plant::model()
			->select(['id', 'structure', ...self::USAGES])
			->whereStructure($eStructure)
			->whereFqn('IN', $fqns)
			->whereProductions(NULL)
			->getCollection();

		foreach($cPlant as $ePlant) {

			$ePlant['productions'] = PlantLib::getProductionIds($ePlant);

			PlantLib::update($ePlant, ['productions']);

		}

	}

	private static function getReportEmpty(array $plants): array {

		return [
			'examined' => 0,
			'attached' => array_fill_keys(array_keys($plants), []),
			'blocked' => [],
			'served' => 0,
			'created' => array_fill_keys(array_keys($plants), 0),
			'existing' => array_fill_keys(array_keys($plants), 0),
			'doubles' => [],
			// Ce qui change sur chaque espèce et chaque ligne de paniers, valeurs d'avant comprises : de quoi revenir en arrière
			'details' => [],
		];

	}

	/**
	 * Le compte rendu, ligne par ligne, pour la console de qui joue la fournée.
	 */
	public static function getReport(array $plants, array $report): array {

		$lines = [];

		$lines[] = $report['examined'].' espèces saisies par les structures examinées';

		foreach($report['attached'] as $fqn => $names) {
			$lines[] = '  '.$fqn.', '.array_sum($names).' rattachements'.($names === [] ? '' : ' : '.implode(', ', array_map(fn($name, $count) => '« '.$name.' » ×'.$count, array_keys($names), $names)));
		}

		if($report['blocked'] !== []) {

			$lines[] = count($report['blocked']).' noms écartés, à trancher à la main ou à admettre dans accepted :';

			foreach($report['blocked'] as $name => $reason) {
				$lines[] = '  « '.$name.' », '.$reason;
			}

		}

		$lines[] = $report['served'].' structures à servir';

		foreach($plants as $fqn => $plant) {
			$lines[] = '  '.$fqn.', '.$report['created'][$fqn].' structures servies, '.$report['existing'][$fqn].' déjà pourvues';
		}

		if($report['doubles'] !== []) {
			$lines[] = count($report['doubles']).' structures portent deux fois la même espèce, à trancher à la main :';
			array_push($lines, ...array_map(fn($double) => '  '.$double, $report['doubles']));
		}

		if($report['details'] !== []) {
			$lines[] = count($report['details']).' espèces et lignes de paniers changées :';
			array_push($lines, ...array_map(fn(string $detail) => '  '.$detail, $report['details']));
		}

		return $lines;

	}

}
?>
