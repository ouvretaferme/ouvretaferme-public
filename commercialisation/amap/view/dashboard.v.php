<?php
new AdaptativeView('/ferme/{id}/tableau-de-bord', function($data, AmapTemplate $t) {

	$t->title = s("Tableau de bord · {value}", $data->e['name']);

	$t->nav = 'amap-dashboard';

	$t->mainContainer = FALSE;

	\Asset::css('amap', 'dashboard.css');

	// Une tête de rang 2 descend sous le nom de l'AMAP et l'onglet maison actif, qui nomment déjà l'écran.
	if($t->getTitleLevel() === 1) {
		$t->mainTitle = \main\DesignUi::getPageHeader(s("Tableau de bord"), tools: \amap\HelpUi::getButton('dashboard', $data->help));
	} else {
		$t->mainTitle = '';
	}

	$t->mainFigures = new \amap\DashboardUi()->getFigures($data->figures);

	if($data->closed) {
		echo '<div class="container">'.\structure\StructureAmapUi::getClosedLine($data->eStructure).'</div>';
	}

	if($data->welcome) {
		echo '<div class="container">'.new \amap\StartUi()->getWelcome().'</div>';
	}

	if($data->startHelp) {
		echo '<div class="container">'.new \amap\StartUi()->getHelp($data->feedbackUrl).'</div>';
	}

	// Sans tête d'écran, le premier titre du contenu suit directement le `h1` de la bande.
	echo new \dashboard\DashboardUi()->getUnivers($data->eStructure, $data->blocks, underHero: ($t->mainTitle === ''));

});

new JsonView('doPostponeStart', function($data, AjaxTemplate $t) {

	$block = '#'.\dashboard\DashboardUi::getBlockId('amap-start');

	// Seul le corps change : le titre de la cellule dépend de la tête de l'écran, que la réponse ne
	// connaît pas, et son pied mène toujours au même endroit. Une mise en route faite emporte la cellule,
	// et le rang large qu'elle était seule à occuper : son filet resterait sans rien au-dessus, ce que
	// `getUnivers()` ne rend pas au rechargement. Le rang large de la bande AMAP ne porte qu'elle
	// (`DashboardStartTest::testTheBlockComesFirstOnItsOwnRow()`), et se retire avec elle.
	// ⚠️ Pas de `:has()` : Firefox 115 ESR le refuse à `querySelector()`, et la SyntaxError arrête
	// toutes les instructions qui suivent (`ajax.js`).
	if($data->start === NULL) {
		$t->qs('.dashboard-univers.util-domain-amap .dashboard-univers-wide')->remove();
		$t->qsa('#amap-start-help')->remove();
	} else {
		$t->qs($block.' > .util-board-column-body')->innerHtml(new \amap\StartUi()->getProcedure($data->eStructure, $data->start));
	}

});
?>
