<?php
namespace quotation;

class SuggestionUi {

	public function __construct() {

		\Asset::css('quotation', 'quotation.css');
		\Asset::js('quotation', 'suggestion.js');

	}

	/**
	 * Le code postal, demandé juste après le consentement.
	 *
	 * Avant les référentiels parce qu'il conditionne la publication : sans zone,
	 * les prix de la structure n'alimentent aucun agrégat. Le texte dit ce qu'on
	 * en fait et ce qu'il en coûte de ne pas le donner — c'est plus convaincant
	 * qu'une formule rassurante, et c'est vrai.
	 */
	public function getIdentityForm(\structure\Structure $eStructure, array $properties): string {

		$form = new \util\FormUi();

		$h = '<div class="util-block">';

			$h .= $form->openAjax('/quotation/suggestion:doUpdateIdentity');
				$h .= $form->hidden('id', $eStructure);

				$h .= '<h2>'.(in_array('legalPostcode', $properties, TRUE) ? s("Où produisez-vous ?") : s("Qui êtes-vous ?")).'</h2>';

				if(in_array('legalPostcode', $properties, TRUE)) {
					$h .= '<p>'.s("Votre département et votre région en sont déduits, pour vous comparer aux producteurs proches de vous plutôt qu'à une moyenne nationale. Sans lui, vos prix ne peuvent entrer dans aucun calcul. Le code postal lui-même n'apparait nulle part dans les relevés de prix.").'</p>';
				}

				// Le SIRET n'est proposé qu'en France, et il est facultatif : le dire ici
				// évite qu'on le prenne pour un blocage de plus avant d'accéder aux prix.
				if(in_array('siret', $properties, TRUE)) {
					$h .= '<p>'.s("Le numéro SIRET est demandé pour accéder aux relevés de prix, réservés aux structures immatriculées. Il n'apparait nulle part dans les relevés.").'</p>';
				}

				$h .= $form->dynamicGroups($eStructure, $properties);

				$h .= $form->group(content: $form->submit(s("Continuer")));

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	public function getSectorsForm(\structure\Structure $eStructure, \Collection $cSector, array $followed, Sector $eSectorAdded = new Sector()): string {

		$form = new \util\FormUi();

		$h = '<div class="util-block">';

			$h .= $form->openAjax('/quotation/suggestion:doUpdateSectors');
				$h .= $form->hidden('id', $eStructure);

				// Le titre nomme la filière apparue, et le groupe qui l'a ajoutée : c'est la
				// seule chose qui explique pourquoi la question revient. Pas de marque « nouveau »
				// en plus sur la ligne, elle en porterait alors deux avec celle du réseau.
				if($eSectorAdded->notEmpty()) {

					$h .= '<h2>'.s("{community} a ajouté la filière {sector}", [
						'community' => encode($eSectorAdded['community']['name']),
						'sector' => encode($eSectorAdded['name']),
					]).'</h2>';

				} else {
					$h .= '<h2>'.s("Que produisez-vous ?").'</h2>';
				}

				// Le champ est rendu ici et dans le panneau de paramétrage par le même
				// helper : la liste dépend des groupes de la ferme, et deux rendus qui
				// divergeraient poseraient deux questions différentes.
				$h .= $form->group(SectorUi::getFollowLabel(), SectorUi::getFollowField($form, $cSector, $followed));

				// « Enregistrer » et non « Commencer » : la ferme qu'on interroge de nouveau
				// contribue depuis des mois, elle ne commence rien.
				$h .= $form->group(content: $form->submit($eSectorAdded->notEmpty() ? s("Enregistrer") : s("Commencer")));

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le titre des relevés de prix, commun aux deux écrans.
	 *
	 * Il était écrit deux fois dans les vues, et les deux avaient déjà divergé :
	 * l'une portait la marque, l'autre le titre du gabarit. Les onglets rendant les
	 * deux pages solidaires, le titre doit l'être aussi.
	 *
	 * La roue de paramétrage n'apparaît qu'avec le consentement : sans lui, elle
	 * n'ouvrirait que des pages elles-mêmes fermées.
	 */
	public function getTitle(\structure\Structure $eStructure, string $tools = ''): string {

		return \main\DesignUi::getPageHeader(
			s("Relevés de prix"),
			logo: \Asset::image('main', 'favicon.svg', ['style' => 'width: 3rem']),
			tools: $tools,
			settings: ($eStructure['consentData'] === TRUE) ? $this->getActions($eStructure) : ''
		);

	}

	/**
	 * Le menu des relevés de prix, dans les actions de l'en-tête.
	 *
	 * Deux entrées qui ne se ressemblent pas — un réglage et une explication — mais
	 * qui partagent d'être hors du geste courant : on vient ici pour saisir des prix
	 * ou pour les lire, pas pour régler ou pour comprendre. Les laisser dehors les
	 * mettait en concurrence avec la saisie ; la méthode traînait en bas de page, où
	 * un lien seul sur une ligne vide se lit comme un oubli.
	 */
	public function getActions(\structure\Structure $eStructure): string {

		$items = '<a href="/quotation/suggestion:updateSettings?id='.$eStructure['id'].'" class="dropdown-item">'.s("Paramétrer les relevés de prix").'</a>';
		$items .= '<a href="'.QuotationUi::url($eStructure).'/methode" class="dropdown-item">'.s("Méthodologie des relevés de prix").'</a>';

		return \main\DesignUi::getGear($items);

	}

	/**
	 * L'état des prix de la structure, en tête de page.
	 *
	 * Remplace la frise des mois : sans fenêtre calendaire, la question n'est
	 * plus « ai-je saisi ce mois-ci ? » mais « mes prix sont-ils encore
	 * valables ? ».
	 */
	public function getStatus(\structure\Structure $eStructure, array $status, bool $first = FALSE, bool $automatic = FALSE): string {

		if($status === []) {
			return '';
		}

		// L'accroche n'apparaît plus ici : elle est réservée aux deux écrans qui posent
		// une question avant de servir les relevés de prix, le consentement au partage et le
		// choix des référentiels. Ceux-là ont besoin d'expliquer à quoi l'on s'engage ;
		// celui qui a déjà répondu vient saisir ses prix, et la lui resservir repousse
		// d'un écran ce qu'il est venu faire.
		//
		// L'offre d'automatisation reste, elle : c'est à l'arrivant qu'elle épargne le
		// plus de travail.
		if($first and $status['published'] === 0) {
			return $this->getAutomation($eStructure, $status, $automatic);
		}

		// Tant que la ferme n'a jamais validé le formulaire, l'état ne compte pas des
		// prix transmis mais des prix proposés : annoncer qu'ils « alimentent les
		// relevés de prix » serait faux, et laisserait croire qu'il n'y a plus rien à faire.
		if($eStructure->conf(\structure\Feature::class)['hasQuotation'] === FALSE) {
			return $this->getUnconfirmed($status).$this->getAutomation($eStructure, $status, $automatic);
		}

		// Le liseré suit l'état : à faire tant qu'un prix tombé ou proposé attend d'être
		// confirmé, puisque ce geste suffit à le remettre dans les relevés, réussi quand
		// tout tient. Un bandeau de la même couleur en toutes circonstances ne se regarde
		// plus au bout de trois visites.
		$accent = ($status['expired'] > 0 or $status['proposed'] > 0) ? 'todo' : 'success';

		$title = p(
			"{value} de vos prix alimente les relevés.",
			"{value} de vos prix alimentent les relevés.",
			$status['published']
		);

		$content = '';

		// Les alertes se collectent avant de s'écrire : à une, un paragraphe comme
		// partout ailleurs ; à plusieurs, une liste, sans quoi trois phrases
		// empilées se lisent comme un seul texte suivi.
		$alerts = [];

		if($status['expired'] > 0) {
			$alerts[] = p(
				"{value} de vos prix est périmé et ne compte plus, confirmez-le pour qu'il compte de nouveau.",
				"{value} de vos prix sont périmés et ne comptent plus, confirmez-les pour qu'ils comptent de nouveau.",
				$status['expired']
			);
		}

		if($status['paused'] > 0) {
			$alerts[] = p(
				"{value} cotation est en pause et n'est pas transmise.",
				"{value} cotations sont en pause et ne sont pas transmises.",
				$status['paused']
			);
		}

		// `expiring` compte les prix qui tombent dans les quinze jours : tant que la
		// première échéance est plus loin, la phrase n'appelle aucun geste et n'est
		// qu'un rappel de plus sur un écran qui en porte déjà. Elle est équivalente à
		// tester la date, et elle est déjà calculée côté Lib.
		if($status['expired'] === 0 and $status['proposed'] === 0 and $status['expiring'] > 0 and $status['nextExpiry'] !== NULL) {
			// Combien expirent à cette date, et non « vos prix » : une saison qui se
			// ferme fait tomber deux prix le 31/08 quand les cent vingt autres tiennent
			// jusqu'à la mi-octobre, et la phrase générale contredisait alors le
			// « valable 9 semaines » lu sur chaque ligne.
			$alerts[] = p(
				"Tout est à jour. {value} de vos prix expire le {date}, vous devrez le confirmer d'ici là pour qu'il continue de compter.",
				"Tout est à jour. {value} de vos prix expirent le {date}, vous devrez les confirmer d'ici là pour qu'ils continuent de compter.",
				$status['nextExpiryCount'],
				['date' => \util\DateUi::numeric($status['nextExpiry'])]
			);
		}

		if(count($alerts) === 1) {

			$content .= '<p>'.$alerts[0].'</p>';

		} else if($alerts !== []) {

			$content .= '<ul>';

				foreach($alerts as $alert) {
					$content .= '<li>'.$alert.'</li>';
				}

			$content .= '</ul>';

		}

		// Au téléphone, la barre du bas compte déjà les prix remplis et les périmés, et la liste commence plus haut
		$h = \main\DesignUi::getAccentCard($accent, NULL, $title, $content, 'quotation-status hide-sm-down', '');

		$h .= $this->getAutomation($eStructure, $status, $automatic);

		return $h;

	}

	/**
	 * L'état d'une ferme qui n'a encore rien transmis.
	 *
	 * Elle voit pourtant des montants dans le formulaire : ils viennent de ses
	 * produits et de ses catalogues, et rien n'est parti tant qu'elle n'a pas validé.
	 * C'est le seul écran où le compte de prix affiché ne mesure pas une
	 * contribution, et le dire vaut mieux que de laisser croire que c'est fait.
	 */
	private function getUnconfirmed(array $status): string {

		// Le compte des propositions plutôt qu'une phrase générale : c'est le nombre
		// de lignes déjà remplies, donc ce que la validation coûte vraiment.
		if($status['proposed'] > 0) {
			$h = '<p>'.p(
				"{value} prix vous est proposé d'après vos produits et vos catalogues. Vérifiez-le puis confirmez vos prix pour qu'il entre dans le prochain relevé et vous ouvre les prix des autres.",
				"{value} prix vous sont proposés d'après vos produits et vos catalogues. Vérifiez-les puis confirmez vos prix pour qu'ils entrent dans le prochain relevé et vous ouvrent les prix des autres.",
				$status['proposed']
			).'</p>';
		} else {
			$h = '<p>'.s("Renseignez vos prix puis confirmez-les pour qu'ils entrent dans le prochain relevé et vous ouvrent les prix des autres producteurs et productrices.").'</p>';
		}

		return \main\DesignUi::getAccentCard('todo', NULL, s("Vos prix ne sont pas encore transmis"), $h, 'quotation-status', '');

	}

	/**
	 * L'accroche de la fonctionnalité.
	 *
	 * Servie tant que la structure n'alimente pas les relevés de prix, y compris sur
	 * l'écran de choix des référentiels : c'est la toute première page qu'un
	 * arrivant voit, et celle où il faut lui dire à quoi il s'engage.
	 */
	public function getStart(array $reference): string {

		return \main\DesignUi::getStartPoster(
			title: s("Situez vos prix par rapport aux autres producteurs avec les relevés de prix"),
			word: s("relevés de prix"),
			slate: [
				'title' => s("Dernier relevé"),
				'subtitle' => \util\DateUi::textual($reference['date'], \util\DateUi::DATE),
				'rows' => [
					[s("Producteurs"), \util\TextUi::number($reference['respondents'])],
					[s("Produits cotés"), \util\TextUi::number($reference['quotations'])],
				],
			],
			tools: [
				['arrow-left-right', s("Échange entre producteurs"), s("Vous renseignez vos prix et vous voyez ceux des autres producteurs."), 'commercialisation'],
				['magic', s("Saisie automatique"), s("Rattachez vos produits aux cotations, et vos prix sont mis à jour automatiquement."), 'commercialisation'],
			],
			toolsLayout: 'cards'
		);

	}

	private function getUnfilter(\structure\Structure $eStructure): string {

		$h = '<div class="util-card quotation-automation">';
			$h .= '<div class="quotation-automation-actions">';
				$h .= '<a href="'.QuotationUi::url($eStructure).'" class="btn btn-outline-primary">'.s("Voir toutes les cotations").'</a>';
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * L'offre d'automatisation, sous l'état.
	 *
	 * Elle ne se montre que s'il y a quelque chose à proposer : sur une structure
	 * dont toutes les cotations sont déjà suivies, elle félicite au lieu d'inviter,
	 * et sur une structure sans aucun produit rattaché elle dit par quoi commencer.
	 */
	private function getAutomation(\structure\Structure $eStructure, array $status, bool $automatic = FALSE): string {

		if($status['eligible'] === 0 and $status['blocked'] === 0 and $status['running'] === 0) {
			return $automatic ? $this->getUnfilter($eStructure) : '';
		}

		// Les bloquées ne comptent pas dans ce verdict : elles n'ont aucun produit
		// rattaché, donc elles ne pouvaient pas basculer, et les exiger à zéro rendait
		// ces félicitations inatteignables. Mesuré sur la structure 7 : une cotation
		// éligible face à 68 sans produit, donc rien du tout une fois la dernière
		// basculée, là où c'est précisément le moment de dire que c'est fait.
		$done = ($status['eligible'] === 0 and $status['running'] > 0);

		if($done) {

			$title = p("Votre cotation est en suivi automatique", "Vos {value} cotations sont en suivi automatique", $status['running']);
			$info = p("Elle suit chaque nuit le tarif de vos produits et de vos catalogues, et son prix reste valable sans que vous reveniez.", "Elles suivent chaque nuit le tarif de vos produits et de vos catalogues, et leur prix reste valable sans que vous reveniez.", $status['running']);

			// Le même complément que sur la carte qui invite : féliciter sans dire ce qui
			// reste ferait croire que tout est réglé alors que des cotations attendent
			// encore un produit.
			if($status['blocked'] > 0) {
				$info .= ' '.p("{value} autre attend que vous lui rattachiez un produit.", "{value} autres attendent que vous leur rattachiez un produit.", $status['blocked']);
			}

		} else if($status['eligible'] > 0) {

			$title = p("{value} de vos cotations peut passer en suivi automatique", "{value} de vos cotations peuvent passer en suivi automatique", $status['eligible']);
			$info = s("Leur prix suivrait chaque nuit le tarif de vos produits et de vos catalogues, et vous n'auriez plus à revenir le confirmer tous les {months} mois.", ['months' => QuotationSetting::VALIDITY_MONTHS]);

			if($status['blocked'] > 0) {
				$info .= ' '.p("{value} autre attend que vous lui rattachiez un produit.", "{value} autres attendent que vous leur rattachiez un produit.", $status['blocked']);
			}

		} else {

			// Il ne reste que des cotations sans produit : la carte n'a rien à faire
			// basculer, elle explique. Une structure qui suit déjà plusieurs cotations
			// n'a plus besoin de l'explication, et la carte ne lui dit rien de ce qui
			// lui manque — quelles cotations, quels produits — ce que la ligne
			// « Rattacher un produit » dit déjà à sa place.
			if($status['running'] >= QuotationSetting::AUTOMATIC_LEARNED) {
				return '';
			}

			$title = s("Vos prix peuvent passer en suivi automatique");
			$info = s("Rattachez un de vos produits à une cotation pour que son prix suive chaque nuit le tarif de ce produit et reste valable sans que vous reveniez.");

		}

		// Au téléphone, l'offre tient dans son titre et se déplie. La vue filtrée reste ouverte : le retour à toutes les
		// cotations est dans sa bande.
		$h = '<div class="util-deck util-deck-fold-sm-down'.($automatic ? ' util-deck-open' : '').' quotation-automation">';

			$h .= \main\DesignUi::getDeckHead('magic', 'commercialisation', $title, more: '<p class="util-deck-detail">'.$info.'</p>', large: TRUE, toggle: \main\DesignUi::getDeckToggle());

			// Les boutons n'apparaissent que s'il y a quelque chose à basculer : sur une
			// structure déjà toute automatique, l'un basculerait zéro cotation et
			// l'autre isolerait une liste vide.
			if($status['eligible'] > 0 or $automatic) {

				$h .= '<div class="util-deck-band util-deck-band-doors util-deck-detail">';

					// « Voir » avant « Tout passer » : on regarde avant de basculer treize
					// cotations d'un coup, et l'ordre de lecture doit le permettre. Le même
					// bouton fait le chemin inverse une fois la vue filtrée — sans lui, il
					// faudrait deviner que le formulaire est tronqué et par quoi.
					$h .= '<a href="'.QuotationUi::url($eStructure).($automatic ? '' : '?automatic=1').'" class="btn btn-sm btn-commercialisation-light">';
						$h .= $automatic ? s("Voir toutes les cotations") : s("Voir");
					$h .= '</a>';

					// ⚠️ Pas un `<a href>` avec data-ajax-method="post" : cet attribut n'est
					// lu que par les liens `data-ajax-submit` (form.js), un lien ordinaire
					// part donc en GET et `ModulePage::write()` lit `POST('id')`. Mesuré : le
					// bouton ne basculait rien, sans la moindre erreur à l'écran.
					if($status['eligible'] > 0) {
						$h .= '<button type="button" class="btn btn-sm btn-commercialisation-light" onclick="QuotationSuggestion.trackAll(this, '.$eStructure['id'].')">'.s("Tout passer en automatique").'</button>';
					}

				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * À qui vont les prix : les relevés de prix généraux, et les groupes de la structure.
	 *
	 * Le réglage vit ici et non dans un panneau de paramétrage parce que c'est au
	 * moment de saisir un prix qu'on se demande à qui il part. Sa conséquence est
	 * dite dans les deux sens : couper ferme aussi les relevés de prix du groupe, qui sont
	 * un échange comme les généraux.
	 *
	 * Le bouton « Confirmer mes prix » d'une collecte qui attend la ferme mène au bouton du bas de
	 * la page, que seule une ferme qui a des cotations porte (`$confirmable`) : sans elles, la page
	 * ne propose aucun geste, et la carte garde la phrase sans bouton.
	 */
	public function getContribution(\structure\Structure $eStructure, \Collection $cCommunity, bool $confirmable): string {

		if($cCommunity->empty()) {
			return '';
		}

		$h = '';

		foreach($cCommunity as $eCommunity) {

			$contributes = ($eCommunity['contributes'] ?? FALSE);

			$info = '<div class="util-card-info">'.($contributes ?
				s("Vos prix comptent dans les relevés de prix de votre réseau, en plus des généraux.") :
				s("Vos prix ne comptent que dans les relevés de prix généraux. Sans votre contribution, ceux du réseau vous restent fermés.")
			).'</div>';

			$button = '';

			if($eCommunity['eCollectAwaited']->notEmpty()) {

				$info .= '<div class="util-card-info"><b>'.s("{name} attend votre confirmation jusqu'au {date}.", [
					'name' => encode($eCommunity['name']),
					'date' => \util\DateUi::numeric($eCommunity['eCollectAwaited']['endsAt'], \util\DateUi::DAY_MONTH),
				]).'</b></div>';

				if($confirmable) {
					$button = '<a href="'.QuotationUi::url($eStructure).'#quotation-confirm" class="btn btn-primary">'.s("Confirmer mes prix").'</a>';
				}

			}

			$h .= $this->getContributionCard($eStructure, $eCommunity, s("Transmettre mes prix à {name}", ['name' => encode($eCommunity['name'])]), $info, $contributes, $button);

		}

		return $h;

	}

	/**
	 * Arrêter de transmettre les prix d'une ferme à un réseau, depuis les relevés de prix du réseau : une carte par ferme du
	 * lecteur qui les transmet (`CollectLib::getStructuresTransmitting()`). La page de prix d'une ferme porte le même geste
	 * (`getContribution()`), mais se ferme à celle qui ne partage pas ses données ou n'a aucun atelier coté. La ferme qui a
	 * arrêté reprend en envoyant ses prix.
	 */
	public function getTransmitting(\Collection $cStructure, \structure\Structure $eStructureCommunity): string {

		$isSingle = ($cStructure->count() === 1);
		$h = '';

		foreach($cStructure as $eStructure) {

			$title = $isSingle ?
				s("Transmettre mes prix à {name}", ['name' => encode($eStructureCommunity['name'])]) :
				s("Transmettre les prix de la ferme {farm} à {name}", ['farm' => encode($eStructure['name']), 'name' => encode($eStructureCommunity['name'])]);

			$info = '<div class="util-card-info">'.s("Vos prix comptent dans les relevés de prix de votre réseau.").'</div>';

			$h .= $this->getContributionCard($eStructure, $eStructureCommunity, $title, $info, TRUE);

		}

		return ($h === '') ? '' : '<div class="mt-2">'.$h.'</div>';

	}

	private function getContributionCard(\structure\Structure $eStructure, \structure\Structure $eStructureCommunity, string $title, string $info, bool $contributes, string $button = ''): string {

		$form = new \util\FormUi();

		$h = '<div class="util-card quotation-contribution">';

			$h .= $form->openAjax('/quotation/suggestion:doUpdateContribution');
				$h .= $form->hidden('id', $eStructure);
				$h .= $form->hidden('community', $eStructureCommunity);
				$h .= $form->hidden('contributes', $contributes ? '0' : '1');

				$h .= '<div class="quotation-contribution-body">';
					$h .= '<div class="util-card-title">'.$title.'</div>';
					$h .= $info;
				$h .= '</div>';

				$h .= '<div class="quotation-contribution-action">';
					$h .= $button;
					$h .= $form->submit($contributes ? s("Arrêter de transmettre") : s("Transmettre"), ['class' => 'btn btn-outline-primary']);
				$h .= '</div>';

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les deux faces des relevés de prix : ce qu'on donne, ce qu'on lit.
	 *
	 * Deux pages et non deux volets d'un même écran — chacune a sa route, et c'est
	 * ce qui permet d'en garder une en mémoire ou de la partager. Les onglets ne
	 * font donc que des liens, sans `Lime.Tab`.
	 */
	public function getTabs(\structure\Structure $eStructure, string $current, bool $regions = FALSE): string {

		$url = QuotationUi::url($eStructure);

		$tabs = '<a href="'.$url.'/resultats" class="tab-item'.(($current === 'results') ? ' selected' : '').'">'.s("Les prix du moment").'</a>';
		$tabs .= '<a href="'.$url.'" class="tab-item'.(($current === 'prices') ? ' selected' : '').'">'.s("Renseigner mes prix").'</a>';

		if($regions) {
			$tabs .= '<a href="'.$url.'/regions" class="tab-item'.(($current === 'regions') ? ' selected' : '').'">'.s("Comparer les régions").'</a>';
		}

		return \main\DesignUi::getPageTabs($tabs, fold: TRUE);

	}

	/**
	 * Le formulaire de saisie : une ligne par cotation, deux prix par ligne.
	 *
	 * Le champ est nommé price[<cotation>_<canal>] — indexé par la propriété, ce
	 * que buildIndex() attend pour valider chaque prix contre le schéma.
	 *
	 * `$cQuotationKnown` rassemble celles dont un prix est déjà renseigné (`SuggestionLib::getKnown()`), en tête de la liste.
	 */
	public function getForm(\structure\Structure $eStructure, \Collection $cQuotation, \Collection $cQuotationKnown, Configuration $eConfiguration, bool $automatic = FALSE): string {

		$urlAll = QuotationUi::url($eStructure);

		if($cQuotation->empty()) {

			// Filtrée et vide, la liste ne dit pas la même chose que vide tout court :
			// les relevés de prix de la structure ne sont pas en cause, c'est la vue. Sans la
			// distinction, on lit « aucun produit » et on croit avoir tout perdu.
			if($automatic) {

				$h = '<div class="util-empty quotation-automation-empty">';
					$h .= '<div>'.s("Aucune cotation ne peut passer en automatique.").'</div>';
					// Le retour en bouton et non en lien dans la phrase : c'est la seule
					// chose à faire depuis cet écran, et un lien noyé dans une ligne de
					// texte gris ne se lit pas comme une sortie.
					$h .= '<a href="'.$urlAll.'" class="btn btn-outline-primary">'.s("Voir toutes les cotations").'</a>';
				$h .= '</div>';

				return $h;

			}

			$h = '<div class="util-empty quotation-automation-empty">';
				$h .= '<div>'.s("Aucune cotation ne vous est proposée pour vos productions.").'</div>';
				// Le réglage des productions est la seule issue de cet écran vide, et il
				// n'existe qu'une fois le partage de données accepté, comme dans le menu.
				if($eStructure['consentData'] === TRUE) {
					$h .= '<a href="/quotation/suggestion:updateSettings?id='.$eStructure['id'].'" class="btn btn-outline-primary">'.s("Paramétrer les relevés de prix").'</a>';
				}
			$h .= '</div>';

			return $h;

		}

		\Asset::js('main', 'basketBar.js');

		$form = new \util\FormUi();

		// Une ferme non assujettie vend au même prix des deux côtés : lui afficher
		// « TTC » et « HT » lui fait chercher une différence qui n'existe pas chez
		// elle. Le drapeau est lu une fois et descend jusqu'aux cellules — il ne
		// change pas d'une ligne à l'autre.
		$vat = (bool)$eStructure->conf()['hasVat'];

		// Le titre dit ce que la liste contient, pas seulement ce qu'on y fait : une
		// liste tronquée sous un titre inchangé se lit comme la liste entière, et on
		// conclut que ses propres cotations ont disparu.
		// Le titre entre dans le conteneur : la confirmation remplace le bloc entier, et
		// « Transmettre mes prix » laissé seul au-dessus du message contredirait ce
		// qu'il annonce.
		$h = '<div id="quotation-entry">';

		// Au téléphone, le titre de la page dit déjà qu'on y transmet ses prix. Celui d'une liste filtrée reste : il est seul
		// à dire qu'elle n'est pas entière.
		$h .= '<h2'.($automatic ? '' : ' class="hide-sm-down"').'>'.($automatic ? s("Les cotations qui peuvent passer en suivi automatique") : s("Transmettre mes prix")).'</h2>';
		$h .= $this->getSearch();
		$h .= $form->openAjax('/quotation/suggestion:doUpdatePrices', ['oninput' => 'QuotationSuggestion.count()']);
			$h .= $form->hidden('id', $eStructure);

			if($cQuotationKnown->notEmpty()) {
				$h .= $this->getGroup($form, $eStructure, s("Déjà renseignés"), $cQuotationKnown, $vat);
			}

			// Un tableau par référentiel : les légumes et les plants ne se comparent
			// pas et ne se remplissent pas dans le même mouvement.
			$quotationsKnown = $cQuotationKnown->getIds();
			$cQuotationOther = $cQuotation->find(fn(Quotation $eQuotation) => in_array($eQuotation['id'], $quotationsKnown, TRUE) === FALSE);

			foreach($cQuotationOther->getColumnCollection('sector', 'sector') as $eSector) {
				$h .= $this->getGroup($form, $eStructure, SectorUi::getLabel($eSector), $cQuotationOther->find(fn(Quotation $eQuotation) => $eQuotation['sector']->is($eSector)), $vat);
			}

			if($eStructure->conf(\structure\Feature::class)['hasQuotation'] == FALSE) {

				$eConfiguration['quotationAlert'] = Configuration::MONTHLY;

				$h .= $form->dynamicGroup(
					$eConfiguration,
					'quotationAlert'
				);

			}

			// Confirmer sans rien changer est un geste plein : il repousse l'échéance de
			// toute la validité. Le bouton ne peut donc pas parler d'enregistrer des
			// modifications, et la phrase qui l'accompagne est là pour que personne ne
			// s'abstienne faute d'avoir quelque chose à corriger.
			$h .= '<br class="hide-sm-down"/>';

			// Au téléphone, le bouton reste en vue avec le compte des champs, tenu par le JS à chaque prix tapé
			$h .= '<div class="util-basket-bar util-basket-bar-sm-down" id="quotation-bar" onrender="QuotationSuggestion.count(); MainBasketBar.hold(this)">';
				$h .= '<div>';
					$h .= '<b data-count="filled" '.attr('data-singular', s("{value} prix rempli", ['value' => '{value}'])).' '.attr('data-plural', s("{value} prix remplis", ['value' => '{value}'])).'></b>';
					$h .= '<div data-count="expired" '.attr('data-singular', s("dont {value} périmé", ['value' => '{value}'])).' '.attr('data-plural', s("dont {value} périmés", ['value' => '{value}'])).'></div>';
				$h .= '</div>';
				$h .= $form->submit(s("Confirmer mes prix"), ['id' => 'quotation-confirm', 'class' => 'btn btn-primary btn-xl', 'onclick' => 'QuotationSuggestion.clearSearch()']);
			$h .= '</div>';

		$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	/**
	 * Au téléphone, la recherche garde les cotations dont le nom contient le texte tapé (`QuotationSuggestion.search()`,
	 * qui la laisse aussi à l'écran sur une fenêtre élargie tant qu'elle n'est pas vide). Elle est hors du formulaire des
	 * prix, qu'Entrée enverrait.
	 */
	private function getSearch(): string {

		$h = '<div id="quotation-finder" class="hide-md-up">';

			$h .= new \util\FormUi()->text('quotationSearch', attributes: [
				'id' => 'quotation-search',
				'prepend' => \Asset::icon('search'),
				'placeholder' => s("Nom du produit…"),
				'clearable' => TRUE,
				'autocomplete' => 'off',
				'oninput' => 'QuotationSuggestion.search(this)',
			]);

			$h .= '<div id="quotation-none" class="hide mt-1">'.\main\DesignUi::getBlockEmpty(s("Aucun produit ne correspond à votre recherche")).'</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Un tableau et son titre, une filière ou les cotations déjà renseignées.
	 */
	private function getGroup(\util\FormUi $form, \structure\Structure $eStructure, string $title, \Collection $cQuotation, bool $vat): string {

		$h = '<div class="quotation-sector">';

			// `h2` comme sur les trois autres écrans : la hiérarchie était cohérente
			// dans la page et pas entre les pages, un titre de filière sortant à
			// 22 px ici et 32 px ailleurs.
			$h .= '<div class="quotation-sector-head"><h2>'.$title.' '.\main\DesignUi::getCounter($cQuotation->count()).'</h2></div>';

			$h .= '<div class="util-table util-table-sticky util-table-plain util-table-stack util-table-stack-compact util-list-cards quotation-entry-grid">';

				$h .= $this->getHeader($vat);

				foreach($cQuotation as $eQuotation) {
					$h .= $this->getRow($form, $eStructure, $eQuotation, $vat);
				}

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce qui remplace le formulaire une fois les prix confirmés.
	 *
	 * Le formulaire s'efface au lieu de rester sous un bandeau : deux cent cinquante
	 * champs qu'on vient de valider n'appellent plus aucun geste, et les laisser
	 * affichés fait douter que l'envoi ait eu lieu. Rien n'est mémorisé — c'est
	 * l'état d'une réponse, pas celui de la structure, et la visite suivante rouvre
	 * le formulaire comme si de rien n'était.
	 */
	public function getConfirmed(\structure\Structure $eStructure): string {

		$url = QuotationUi::url($eStructure);

		$h = '<div id="quotation-confirmed" class="util-block-success">';

			$h .= '<h3>'.s("Merci, vos prix sont transmis.").'</h3>';

			$h .= '<p>'.s("Vos prix alimentent les relevés de prix jusqu'au {date}. Repassez avant cette date pour les confirmer, et ils continueront de compter.", [
				'date' => \util\DateUi::numeric(SuggestionLib::getValidUntil()),
			]).'</p>';

			// Pas de `util-buttons` : c'est une grille de trois cartes, pas deux boutons côte à côte.
			$h .= '<div class="mt-1">';

				$h .= '<a href="'.$url.'/resultats" class="btn btn-primary">'.s("Voir les prix du moment").'</a> ';

				$h .= '<a href="'.$url.'" class="btn btn-outline-primary">'.s("Revoir mes prix").'</a>';

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * L'en-tête d'une grille, que le téléphone ne montre pas : chaque champ y porte son libellé.
	 *
	 * Une grille et non un tableau. Les deux disent la même chose ici — des
	 * colonnes qui s'alignent d'une ligne à l'autre — mais un tableau n'a qu'une
	 * réponse au rétrécissement : déborder. La grille en a une par palier, parce
	 * que le gabarit vit dans la feuille de style et non dans le balisage.
	 *
	 * Chaque ligne est elle-même une grille en `subgrid` : elle reprend les pistes
	 * du conteneur au lieu de les recalculer, ce qui donne l'alignement du tableau
	 * tout en gardant la ligne comme un seul élément — c'est lui qui porte le
	 * survol, l'alternance et, au téléphone, la carte.
	 */
	private function getHeader(bool $vat): string {

		$h = '<div class="util-table-head">';

			$h .= '<div>'.s("Cotation").'</div>';
			// L'assiette sous l'intitulé plutôt qu'à côté : la colonne est étroite, et
			// c'est la mention que l'œil cherche en descendant dans la grille.
			$h .= '<div>'.s("Vente directe").($vat ? '<small class="quotation-head-taxes">'.s("TTC").'</small>' : '').'</div>';
			$h .= '<div>'.s("Vente en magasin").($vat ? '<small class="quotation-head-taxes">'.s("HT").'</small>' : '').'</div>';

			// Déléguer la tenue d'un prix demande de savoir ce qu'on délègue :
			// l'explication vaut pour toute la colonne, elle se donne une fois en
			// tête plutôt que sur chacune des vingt lignes. En menu déroulant et
			// non en `title` : deux phrases dans une infobulle de navigateur se
			// lisent mal et s'effacent au premier mouvement de souris.
			$h .= '<div>';
				$h .= s("Suivi automatique du prix").' ';
				$h .= '<a data-dropdown="bottom-start" class="quotation-info">'.\Asset::icon('info-circle').'</a>';
				$h .= '<div class="dropdown-list quotation-info-list">';
					$h .= '<div class="dropdown-text"><b>'.s("Le suivi automatique").'</b><br/>'.s("Chaque nuit, la moyenne du tarif de vos produits rattachés et de leurs prix en catalogue est calculée, ramenée à l'unité de la cotation.").'</div>';
					$h .= '<div class="dropdown-text">'.s("Si elle s'écarte de plus de {value} de votre prix actuel, celui-ci est mis à jour et sa validité repart pour {months} mois. Corriger vous-même un prix désactive le suivi de cette cotation.", [
						'value' => \util\TextUi::money(QuotationSetting::AUTOMATIC_THRESHOLD, precision: 2),
						'months' => QuotationSetting::VALIDITY_MONTHS,
					]).'</div>';
				$h .= '</div>';
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Une ligne seule, pour la remplacer en place après un geste qui ne concerne
	 * qu'elle : basculer le suivi, rattacher un produit, répondre à une suggestion.
	 * Recharger toute la page effaçait les prix tapés dans les autres lignes et pas
	 * encore confirmés.
	 */
	public function getRowRefreshed(\structure\Structure $eStructure, Quotation $eQuotation): string {

		// La barre du bas recompte les champs, que la ligne remplacée a pu remplir ou vider
		return $this->getRow(new \util\FormUi(), $eStructure, $eQuotation, (bool)$eStructure->conf()['hasVat'], 'onrender="QuotationSuggestion.count()"');

	}

	private function getRow(\util\FormUi $form, \structure\Structure $eStructure, Quotation $eQuotation, bool $vat, string $attributes = ''): string {

		$paused = ($eQuotation['paused'] ?? FALSE);
		$expired = $paused ? NULL : $this->getExpiredTogether($eQuotation);

		// Au téléphone, le rang ouvre la feuille de la cotation, qui porte ce que la dernière colonne porte au bureau. Une
		// cotation en pause n'a que « Reprendre ».
		$h = '<div id="quotation-entry-row-'.$eQuotation['id'].'" class="util-table-row quotation-entry-row'.($paused ? ' is-paused' : ' util-table-row-open').'" '.$attributes.'>';

			$name = '<span class="util-list-subject">';
				$name .= '<span>'.encode($eQuotation['name']).'</span> ';
				$name .= '<small class="quotation-entry-unit">'.s("par {unit}", ['unit' => encode($eQuotation['unit']['singular'])]).'</small>';
				if($expired !== NULL) {
					$name .= ' <span class="util-table-stack-card-only"><small class="quotation-entry-unit">·&nbsp;</small><small class="util-annotation">'.$expired.'</small></span>';
				}
			$name .= '</span>';

			$h .= '<div class="quotation-entry-name">';
				$h .= TableUi::getVignette($eQuotation, $name);
			$h .= '</div>';

			if($paused) {

				$h .= $this->getPause($eStructure, $eQuotation);

			} else {

				$h .= $this->getPriceCell($form, $eQuotation, Suggestion::PRIVATE, $vat, $expired !== NULL);
				$h .= $this->getPriceCell($form, $eQuotation, Suggestion::PRO, $vat, $expired !== NULL);
				$h .= '<div class="util-table-stack-action util-table-stack-card-only"><a href="'.$this->getSheetUrl($eStructure, $eQuotation).'">'.\Asset::icon('chevron-right').'</a></div>';
				$h .= $this->getSourceCell($form, $eStructure, $eQuotation);

			}

		$h .= '</div>';

		return $h;

	}

	private function getPauseItem(\structure\Structure $eStructure, Quotation $eQuotation): string {

		if($eQuotation['paused'] ?? FALSE) {
			return '';
		}

		return '<a class="dropdown-item" onclick="'.$this->getPauseCall($eStructure, $eQuotation, TRUE).'">'.s("Ne plus transmettre cette cotation").'</a>';

	}

	private function getPauseCall(\structure\Structure $eStructure, Quotation $eQuotation, bool $paused): string {
		return 'QuotationSuggestion.updatePause(this, '.$eStructure['id'].', '.$eQuotation['id'].', '.($paused ? 'true' : 'false').')';
	}

	private function getPause(\structure\Structure $eStructure, Quotation $eQuotation): string {

		$h = '<div class="quotation-pause util-table-stack-block">';

			$h .= '<span>'.s("Ce prix n'est plus transmis depuis le {value}", ['value' => \util\DateUi::numeric($eQuotation['pausedSince'])]).'</span>';

			$h .= '<button type="button" class="btn btn-sm btn-outline-primary" onclick="'.$this->getPauseCall($eStructure, $eQuotation, FALSE).'">'.s("Reprendre").'</button>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le suivi et sa matière, dans une seule cellule.
	 *
	 * Les deux colonnes disaient une seule chose : d'où vient ce prix et est-ce
	 * qu'il se tient tout seul. Le suivi n'est pas une propriété de la cotation
	 * mais de ses produits rattachés — sans eux il n'existe pas. Séparés, il
	 * fallait lire deux cellules pour reconstituer une phrase, et la colonne de
	 * suivi restait grise et inerte sur les lignes sans produit.
	 */
	private function getSourceCell(\util\FormUi $form, \structure\Structure $eStructure, Quotation $eQuotation): string {

		// Une seule cellule de grille, deux blocs dedans : l'interrupteur à gauche, le
		// rattachement à droite. Toutes les lignes reçoivent la même piste, donc les
		// boutons s'alignent d'une ligne à l'autre sans qu'aucune largeur soit fixée —
		// c'est ce que les deux cellules d'avant servaient à obtenir.
		$h = '<div class="quotation-source util-table-stack-table-only">';

			$h .= '<div class="quotation-source-head">';
				$h .= $this->getTracking($form, $eStructure, $eQuotation);
				$h .= $this->getProducts($eStructure, $eQuotation);
			$h .= '</div>';

			// Les propositions sous les deux, sur toute la largeur de la cellule : elles
			// portent un nom de produit et deux boutons, et rangées dans la colonne de
			// droite elles s'y écrasaient contre le bord.
			$h .= $this->getSuggestions($eStructure, $eQuotation, $eQuotation['cQuotationProductSuggested'] ?? new \Collection());

		$h .= '</div>';

		return $h;

	}

	private static function getAttachLabel(): string {

		return s("Rattachez un produit pour activer le suivi automatique des prix");

	}

	/**
	 * L'interrupteur, à gauche de la liste des produits.
	 *
	 * Son libellé prend trois formes : éteint il dit le geste, allumé il dit
	 * l'état — une fois le suivi en place, « activer » n'a plus rien à proposer —,
	 * et sans produit il dit par quoi commencer plutôt que de proposer une bascule
	 * impossible.
	 */
	private function getTracking(\util\FormUi $form, \structure\Structure $eStructure, Quotation $eQuotation): string {

		$trackable = ($eQuotation['trackable'] ?? FALSE);
		$tracked = ($eQuotation['tracked'] ?? FALSE);

		$h = '<div class="quotation-source-tracking">';

			// Sans produit rattaché, pas d'interrupteur du tout : un bouton éteint et
			// grisé se lit comme une panne, alors qu'il ne manque qu'un rattachement.
			// La phrase dit quoi faire, elle suffit.
			if($trackable) {

				$h .= '<div class="quotation-source-tracking-head">'.$this->getTrackingSwitch($form, $eStructure, $eQuotation).'</div>';

			}

			if($trackable === FALSE) {
				$label = self::getAttachLabel();
			} else if($tracked) {
				$label = s("Suivi automatique activé");
			} else {
				$label = s("Activer le suivi automatique");
			}

			$h .= '<div class="quotation-source-tracking-label">'.\Asset::icon('magic').' '.$label.'</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * L'interrupteur seul, sur la ligne d'une cotation et dans sa feuille.
	 */
	private function getTrackingSwitch(\util\FormUi $form, \structure\Structure $eStructure, Quotation $eQuotation): string {

		$tracked = ($eQuotation['tracked'] ?? FALSE);

		// À l'allumage, un panneau dit d'où viendra le prix : quels produits,
		// comment ils se combinent, et ce que ça donne aujourd'hui. Un producteur
		// découvrait sinon une moyenne entre deux produits qu'il ne compare pas —
		// sa courgette et son gros calibre — sans rien pour la rattacher à ce
		// qu'il vend. Le panneau se coupe depuis lui-même (quotationConfirmTracking),
		// une fois la règle comprise ; le JS ne l'ouvre que si le réglage le dit.
		$confirm = ($tracked === FALSE and $eStructure->conf(Configuration::class)['quotationConfirmTracking']);

		$switch = $form->switch(
			'tracked['.$eQuotation['id'].']',
			$tracked,
			[
				'class' => 'field-switch-sm',
				'onchange' => 'QuotationSuggestion.updateTracking(input, '.$eStructure['id'].', '.$eQuotation['id'].', '.($confirm ? 'true' : 'false').')',
			]
		);

		if($tracked === FALSE) {
			return $switch;
		}

		// La confirmation d'extinction reste native : activer ne fait rien
		// perdre, éteindre si. Elle est posée sur une enveloppe et non sur
		// l'interrupteur — `$form->switch()` n'émet que ses propres attributs.
		// Elle fonctionne malgré le `onclick` en ligne de l'interrupteur parce
		// que `delegateEventListener` écoute en **capture** : le handler de
		// `data-confirm` s'exécute avant que l'événement n'atteigne sa cible.
		return '<span data-confirm="'.encode(s("Désactiver le suivi automatique de cette cotation ? Son prix ne suivra plus le tarif de vos produits, et vous devrez le confirmer tous les {months} mois.", ['months' => QuotationSetting::VALIDITY_MONTHS])).'">'.$switch.'</span>';

	}

	/**
	 * Ce que le suivi automatique va faire, avant qu'on l'allume.
	 *
	 * Un panneau et non un `confirm()` natif : le texte liste des produits et des
	 * prix, et la boîte du navigateur le tronquait derrière un ascenseur, sans
	 * mise en forme. Le détail par produit vient de SuggestionLib::addProposals(),
	 * qui le calcule de toute façon pour le total. Le formulaire poste vers
	 * doUpdateTracking, exactement comme l'interrupteur : le panneau ne fait
	 * qu'expliquer avant le même geste.
	 */
	public function confirmTracking(\structure\Structure $eStructure, Quotation $eQuotation): \Panel {

		$form = new \util\FormUi();

		$vat = (bool)$eStructure->conf()['hasVat'];
		$unit = encode($eQuotation['unit']['short'] ?? $eQuotation['unit']['singular'] ?? '');
		$details = $eQuotation['proposalDetail'] ?? [];

		$body = $form->openAjax('/quotation/suggestion:doUpdateTracking');

			$body .= $form->hidden('id', $eStructure);
			$body .= $form->hidden('quotation', $eQuotation);
			$body .= $form->hidden('tracked', 1);

			$text = s("Chaque nuit, le prix de cette cotation sera recalculé à partir du tarif de vos produits et de leurs prix en catalogue, et il restera valable sans que vous reveniez.");
			$text .= '<br/>';

			// La règle est dite en clair parce que c'est elle qui surprend : deux
			// produits de gamme différente pèsent autant l'un que l'autre.
			if(count($details) > 1) {
				$text .= s("Pour chaque produit, la moyenne de son tarif et de ses prix en catalogue est ramenée à l'unité de la cotation. Le prix retenu est ensuite la moyenne entre les produits, à parts égales.");
			} else {
				$text .= s("Le prix retenu est la moyenne du tarif du produit et de ses prix en catalogue, ramenée à l'unité de la cotation.");
			}

			$body .= \main\DesignUi::getCallout('info', '<p>'.$text.'</p>');

			// Un tableau et non une liste : les deux canaux se lisent en colonnes, et
			// le prix retenu se pose en pied, sous les produits qui le composent — la
			// moyenne se voit avant de se lire.
			$body .= '<table class="tr-bordered quotation-tracking-table">';

				$body .= '<thead><tr>';
					$body .= '<th>'.($details === [] ? '' : s("Produit")).'</th>';
					$body .= '<th class="text-end">'.self::getPriceName(Suggestion::PRIVATE, $vat).'</th>';
					$body .= '<th class="text-end">'.self::getPriceName(Suggestion::PRO, $vat).'</th>';
				$body .= '</tr></thead>';

				$body .= '<tbody>';

					foreach($details as $detail) {

						$body .= '<tr>';
							$body .= '<td>'.encode($detail['name']).'</td>';
							$body .= '<td class="text-end">'.$this->getTrackingPrice($detail[Suggestion::PRIVATE] ?? NULL, $unit).'</td>';
							$body .= '<td class="text-end">'.$this->getTrackingPrice($detail[Suggestion::PRO] ?? NULL, $unit).'</td>';
						$body .= '</tr>';

					}

					$body .= '<tr class="tr-bold quotation-tracking-total">';
						$body .= '<td>'.s("Prix retenu aujourd'hui").'</td>';
						$body .= '<td class="text-end">'.$this->getTrackingPrice($eQuotation['proposalPrivate'], $unit).'</td>';
						$body .= '<td class="text-end">'.$this->getTrackingPrice($eQuotation['proposalPro'], $unit).'</td>';
					$body .= '</tr>';

				$body .= '</tbody>';

			$body .= '</table>';

			$body .= '<div class="quotation-tracking-actions">';
				$body .= $form->submit(s("Activer le suivi automatique")).' ';
				$body .= $form->checkbox('quotationConfirmTrackingStop', '1', [
					'callbackLabel' => fn($input) => $input.'  '.s("J'ai compris, ne plus afficher cette explication"),
				]);
			$body .= '</div>';

		$body .= $form->close();

		return new \Panel(
			id: 'panel-quotation-tracking',
			title: s("Suivi automatique du prix"),
			subTitle: encode($eQuotation['name']),
			body: $body
		);

	}

	private function getTrackingPrice(?float $price, string $unit): string {

		if($price === NULL) {
			return \util\TextUi::none();
		}

		return '<b>'.\util\TextUi::money($price).'</b> <small class="color-muted">/ '.$unit.'</small>';

	}

	/**
	 * Les produits qui alimentent le prix, repliés dans un menu.
	 *
	 * Nommés un par un et non comptés : « d'après 3 produits » ne dit pas
	 * *lesquels*, et c'est la question qu'on se pose quand un prix proposé ne
	 * ressemble à rien. Mais dépliés sur chaque ligne, ils faisaient une colonne
	 * plus haute que tout le reste — le menu garde les noms à un clic sans les
	 * imposer à qui ne les cherche pas.
	 *
	 * Les propositions de rattachement, elles, ne sont pas ici : elles sont rendues
	 * sous la cellule entière par getSourceCell(), sur toute sa largeur.
	 */
	private function getProducts(\structure\Structure $eStructure, Quotation $eQuotation): string {

		$cQuotationProduct = $eQuotation['cQuotationProduct'] ?? new \Collection();

		$url = $this->getSheetUrl($eStructure, $eQuotation);

		$h = '<div class="quotation-source-products">';

			// Rien de rattaché : le bouton direct plutôt qu'un menu déroulant qui
			// n'aurait qu'une entrée. Les propositions éventuelles ne sont plus ici,
			// elles sont posées sous la cellule entière.
			if($cQuotationProduct->empty()) {

				$item = $this->getPauseItem($eStructure, $eQuotation);

				// Un seul bouton qui déroule, et non un bouton flanqué d'un « ⋯ » : c'est
				// ce que le produit fait quand une action principale en cache d'autres
				// (`shop/ui/ShopManage.u.php:339`). Sans second geste, il reste un lien
				// simple, comme au même endroit.
				if($item === '') {

					$h .= '<a href="'.$url.'" class="btn btn-outline-primary">'.s("Rattacher un produit").'</a>';
					$h .= '</div>';

					return $h;

				}

				$h .= '<a data-dropdown="bottom-end" class="btn btn-outline-primary dropdown-toggle">'.s("Rattacher un produit").'</a>';

				$h .= '<div class="dropdown-list">';
					$h .= '<a href="'.$url.'" class="dropdown-item">'.s("Rattacher un produit").'</a>';
					$h .= '<div class="dropdown-divider"></div>';
					$h .= $item;
				$h .= '</div>';

				$h .= '</div>';

				return $h;

			}

			$label = p("{value} produit", "{value} produits", $cQuotationProduct->count());

			// `bottom-end` et non `bottom-start` : le bouton vit dans la dernière colonne,
			// et le repli automatique de Lime.Stick.move() compare à window.innerWidth,
			// barre de défilement comprise — il laisse donc passer une quinzaine de
			// pixels de débordement sur un contrôle collé au bord droit.
			$h .= '<a data-dropdown="bottom-end" class="btn btn-outline-primary dropdown-toggle">';

				// Les vignettes avant le compte : sur une ligne de tableau, la couleur
				// d'un produit se reconnaît plus vite que son nom, et elle dit déjà d'où
				// vient le prix sans qu'on ait à ouvrir le menu. Elles se chevauchent aux
				// deux tiers, ce qui en loge six dans moins de trois — au delà, le
				// compte, qui est l'information exacte, serait rejeté hors du regard.
				$vignettes = 0;

				foreach($cQuotationProduct as $eQuotationProduct) {

					if($vignettes >= 6) {
						break;
					}

					$h .= \product\ProductUi::getVignette($eQuotationProduct['product'], '1.75rem');
					$vignettes++;

				}

				$h .= $label;
			$h .= '</a>';

			$h .= '<div class="dropdown-list">';

				foreach($cQuotationProduct as $eQuotationProduct) {

					$eProduct = $eQuotationProduct['product'];

					$h .= '<div class="dropdown-item quotation-source-line">';

						$h .= '<a href="'.\product\ProductUi::url($eProduct).'" class="quotation-source-item">';
							$h .= \product\ProductUi::getVignette($eProduct, '1.125rem');
							$h .= '<span>'.$this->getProductName($eProduct).'</span>';
							// L'unité du produit, pas celle de la cotation : c'est la seule chose
							// qui distingue deux lignes du même nom — « Tomate cerise » au kilo et
							// « Tomate cerise » en barquette — et c'est elle qui explique un prix
							// qui paraît hors sol une fois converti.
							$h .= $this->getProductUnit($eProduct);
						$h .= '</a>';

						$h .= $this->getDetachButton($eStructure, $eQuotation, $eProduct);

					$h .= '</div>';

				}

				if($cQuotationProduct->notEmpty()) {
					$h .= '<div class="dropdown-divider"></div>';
				}

				$h .= '<a href="'.$url.'" class="dropdown-item">'.s("Rattacher un autre produit").'</a>';

				$item = $this->getPauseItem($eStructure, $eQuotation);

				if($item !== '') {
					$h .= '<div class="dropdown-divider"></div>'.$item;
				}

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les rattachements proposés, à même la ligne et non dans le menu.
	 *
	 * Une réponse attendue qui n'existe que derrière un menu fermé n'est jamais
	 * donnée : le compte porté par le bouton disait qu'il y avait quelque chose à
	 * faire sans dire quoi, et il fallait ouvrir pour l'apprendre. Dépliées, les
	 * propositions se répondent d'un clic depuis la ligne.
	 */
	private function getSuggestions(\structure\Structure $eStructure, Quotation $eQuotation, \Collection $cQuotationProductSuggested): string {

		if($cQuotationProductSuggested->empty()) {
			return '';
		}

		$h = '<div class="quotation-source-suggestions">';

			// Un titre, sinon deux boutons apparaissent sous la ligne sans qu'on sache
			// à quoi ils répondent : le nom du produit ne dit pas que c'est une
			// proposition, il ressemble à un rattachement déjà fait.
			$h .= '<h6 class="mb-0">'.p("Suggestion de produit", "Suggestions de produit", $cQuotationProductSuggested->count()).'</h6>';

			foreach($cQuotationProductSuggested as $eQuotationProduct) {

				$eProduct = $eQuotationProduct['product'];

				$h .= '<div class="quotation-source-suggestion">';

					$h .= '<span class="quotation-source-item">';
						$h .= \product\ProductUi::getVignette($eProduct, '1.125rem');
						$h .= '<span>'.$this->getProductName($eProduct).'</span>';
						$h .= $this->getProductUnit($eProduct);
					$h .= '</span>';

					$h .= '<span class="quotation-source-answer">';
						$h .= $this->getSuggestionButton($eStructure, $eQuotation, $eProduct, Product::ACCEPTED, s("Ajouter"));
						$h .= $this->getSuggestionButton($eStructure, $eQuotation, $eProduct, Product::REFUSED, \Asset::icon('x-lg'));
					$h .= '</span>';

				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le bouton d'une réponse à une suggestion.
	 *
	 * ⚠️ Surtout pas un `<form>` : la cellule est déjà à l'intérieur du formulaire
	 * des prix, et un formulaire imbriqué est ignoré par le navigateur, si bien que le
	 * bouton devient celui du formulaire englobant. Mesuré : le premier clic sur
	 * « Ajouter » a validé toute la colonne des prix au lieu d'accepter la
	 * suggestion. Le clic est donc porté par le JS, qui poste à part.
	 */
	private function getSuggestionButton(\structure\Structure $eStructure, Quotation $eQuotation, \product\Product $eProduct, string $status, string $label): string {

		$class = 'btn btn-sm btn-outline-primary';

		$call = 'QuotationSuggestion.answer(this, '.$eStructure['id'].', '.$eQuotation['id'].', '.$eProduct['id'].', \''.$status.'\')';

		return '<button type="button" class="'.$class.'" onclick="'.$call.'">'.$label.'</button>';

	}

	/**
	 * Le nom d'un produit rattaché, sa famille comprise quand il est une variante.
	 *
	 * Deux variantes d'une même famille peuvent être rattachées à la même cotation, et rien ne
	 * les distinguerait sans cela : mesuré, deux « Aillet » du même producteur sous la cotation
	 * Aillet. C'est le nom que la reconnaissance lit, posé par `SuggestionLib::addProducts()` :
	 * un producteur ne doit pas voir une graphie et le rattachement en employer une autre.
	 */
	private function getProductName(\product\Product $eProduct): string {
		return encode($eProduct['recognitionName']);
	}

	/**
	 * Le détachement d'un produit, sur sa ligne.
	 *
	 * `btn-color-primary` et non `btn-outline-danger` : vingt-sept anneaux rouges
	 * dans une colonne pour un geste qui demande de toute façon confirmation.
	 */
	/**
	 * L'unité d'un produit rattaché, à côté de son nom.
	 *
	 * Muette quand le produit n'en a pas : une parenthèse vide se lit comme une
	 * donnée manquante alors qu'elle ne manque à personne.
	 */
	private function getProductUnit(\product\Product $eProduct): string {

		$unit = $eProduct['unit']['singular'] ?? NULL;

		// Entre parenthèses : sans elles « Épinard kg » se lit comme un nom de produit
		// en deux mots, et l'unité passe pour une partie du nom.
		return ($unit === NULL) ? '' : '<span class="quotation-source-unit">('.encode($unit).')</span>';

	}

	private function getDetachButton(\structure\Structure $eStructure, Quotation $eQuotation, \product\Product $eProduct): string {

		$call = 'QuotationSuggestion.answer(this, '.$eStructure['id'].', '.$eQuotation['id'].', '.$eProduct['id'].', \''.Product::REFUSED.'\')';

		$confirm = s("Retirer {value} de cette cotation ? Ce produit ne comptera plus dans son prix.", ['value' => encode($eProduct['name'])]);

		// Le bouton vit dans un menu sombre, et `btn-transparent-light` est la variante
		// du socle pour un fond sombre : icône blanche sur un voile clair.
		return '<button type="button" class="btn btn-only-icon btn-xs btn-transparent-light" '.
			'data-confirm="'.encode($confirm).'" '.
			'onclick="'.$call.'">'.\Asset::icon('trash').'</button>';

	}

	private function getSheetUrl(\structure\Structure $eStructure, Quotation $eQuotation): string {
		return '/quotation/suggestion:updateProducts?id='.$eStructure['id'].'&quotation='.$eQuotation['id'];
	}

	/**
	 * L'état d'une cotation, en tête de sa feuille : ses deux prix et, dès qu'un produit lui est rattaché, son suivi
	 * automatique. Un geste fait dans la feuille le réécrit (`suggestion.v.php`).
	 */
	public function getSheet(\structure\Structure $eStructure, Quotation $eQuotation): string {

		$vat = (bool)$eStructure->conf()['hasVat'];
		$unit = encode($eQuotation['unit']['short'] ?? $eQuotation['unit']['singular']);

		$items = '';

		foreach([Suggestion::PRIVATE, Suggestion::PRO] as $type) {

			$price = $this->getPrice($eQuotation, $type);
			$state = $this->getPriceState($eQuotation, $type, $price);

			$value = ($price === NULL and $state !== '') ? '' : $this->getTrackingPrice($price, $unit).' ';

			$items .= \main\DesignUi::getRecordItem(
				self::getPriceName($type, $vat),
				$value.($state === '' ? '' : '<span class="util-annotation">'.$state.'</span>')
			);

		}

		if($eQuotation['trackable'] ?? FALSE) {
			$items .= \main\DesignUi::getRecordItem(s("Suivi automatique"), $this->getTrackingSwitch(new \util\FormUi(), $eStructure, $eQuotation));
		}

		return \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>', layout: 'plain', fit: 'wide', attributes: ['id' => 'quotation-sheet'], class: 'mb-1');

	}

	/**
	 * La feuille d'une cotation : son état, le rattachement de ses produits, et sa mise en pause.
	 *
	 * Deux listes et non une : les produits qui portent l'espèce de la cotation,
	 * puis ceux qui n'en portent aucune. Les seconds ne sont jamais cochés d'avance
	 * — 42 % des produits n'ont pas d'espèce, et deviner à partir du nom se trompe
	 * plus souvent qu'il n'aide (« Chou » n'est pas « Chou blanc »).
	 */
	public function updateProducts(\structure\Structure $eStructure, Quotation $eQuotation, \Collection $cProduct, \Collection $cUnit, \Collection $cPlant): \Panel {

		$form = new \util\FormUi();

		// Hors du formulaire de rattachement : l'interrupteur et la pause postent chacun de leur côté
		$body = $this->getSheet($eStructure, $eQuotation);

		$body .= $form->openAjax('/quotation/suggestion:doUpdateProducts');
			$body .= $form->hidden('id', $eStructure);
			$body .= $form->hidden('quotation', $eQuotation);

			if($cProduct->notEmpty()) {

				$body .= \main\DesignUi::getCallout('info', s("Cochez les produits que vous vendez sous cette cotation.<br/>Leur tarif servira à calculer votre prix."));

				$body .= '<div class="quotation-attach">';

					foreach($cProduct as $eProductCandidate) {
						$body .= $this->getProductChoice($form, $eProductCandidate);
					}

				$body .= '</div>';

			} else {

				$body .= '<p>'.s("Aucun de vos produits n'est rangé sous l'espèce de cette cotation. Vous pouvez tout de même rattacher un produit qui n'a pas d'espèce.").'</p>';

			}

			// L'autocomplétion propose exactement ce que le rattachement accepte :
			// unité convertible, et espèce de la cotation ou espèce indéterminée. Ces
			// derniers viennent après, en seconde intention — un produit sans espèce
			// n'est pas retenu parce qu'il correspond, mais parce que rien ne permet
			// de l'écarter.
			$body .= $this->getProductSearch($form, $eStructure, $cProduct, $cUnit, $cPlant);

			$body .= $form->submit(s("Enregistrer"));

		$body .= $form->close();

		if(($eQuotation['paused'] ?? FALSE) === FALSE) {
			$body .= '<button type="button" class="btn btn-outline-primary mt-2" onclick="'.$this->getPauseCall($eStructure, $eQuotation, TRUE).'">'.s("Ne plus transmettre cette cotation").'</button>';
		}

		return new \Panel(
			id: 'panel-quotation-products',
			title: encode($eQuotation['name']),
			subTitle: s("par {unit}", ['unit' => encode($eQuotation['unit']['singular'])]),
			body: $body
		);

	}

	/**
	 * Le champ qui rattache un produit absent de la liste.
	 *
	 * Les produits déjà proposés en sont exclus : les voir deux fois, cochés d'un
	 * côté et proposés de l'autre, ferait douter de ce que vaut la case cochée.
	 */
	private function getProductSearch(\util\FormUi $form, \structure\Structure $eStructure, \Collection $cProduct, \Collection $cUnit, \Collection $cPlant): string {

		['query' => $query, 'results' => $results] = $form->autocomplete(
			'product[]',
			'/product/product:query',
			[
				'structure' => $eStructure['id'],
				'exclude' => implode(',', $cProduct->getIds()),
				'distribution' => \product\Product::PRODUCTION,
				'unit' => implode(',', $cUnit->getIds()),
				'plant' => implode(',', $cPlant->getIds()),
			],
			NULL,
			[],
			FALSE,
			FALSE,
			['placeholder' => s("Tapez un nom de produit")]
		);

		// Hors de $form->group() : le champ occupe toute la largeur du panneau, comme
		// les cartes au-dessus. Dans un groupe, il se serait rangé dans la colonne de
		// droite, sous un libellé absent.
		$h = '<h4>'.s("Ajouter un autre produit").'</h4>';

		$h .= '<div class="quotation-attach-search">';
			$h .= $form->inputGroup($form->addon(\Asset::icon('box')).$query);
			$h .= $results;
		$h .= '</div>';

		return $h;

	}

	private function getProductChoice(\util\FormUi $form, \product\Product $eProduct): string {

		$h = '<label class="quotation-attach-item">';

			$h .= $form->inputCheckbox('product[]', $eProduct['id'], ['checked' => $eProduct['attached']]);

			$h .= \product\ProductUi::getVignette($eProduct, '2rem');

			$h .= '<div>';
				// Le nom de la famille est ajouté par getName() quand celui de la variante ne le porte
				// pas : deux variantes de familles différentes peuvent porter le même nom, et c'est ici
				// que le producteur choisit. La sélection de getProductsForQuotation() charge déjà
				// `variantOf` et `variants` pour la reconnaissance, donc aucune requête de plus.
				$h .= '<div>'.$eProduct->getName('html', withPrincipal: TRUE).'</div>';
				$h .= '<span class="quotation-entry-unit">'.encode($eProduct['unit']['singular'] ?? '').'</span>';

				// Un produit déjà pris par une autre cotation ne se coche pas sans
				// conséquence : le dire évite de croire à un doublon.
				if($eProduct['eQuotationOther']->notEmpty()) {
					$h .= '<div class="quotation-ignored">'.s("Actuellement rattaché à {value}", encode($eProduct['eQuotationOther']['name'])).'</div>';
				}

			$h .= '</div>';

		$h .= '</label>';

		return $h;

	}

	/**
	 * Le nom d'un prix, le circuit de vente et son assiette quand la structure est assujettie.
	 */
	private static function getPriceName(string $type, bool $vat): string {

		return match($type) {
			Suggestion::PRIVATE => s("Vente directe").($vat ? ' <small>'.s("TTC").'</small>' : ''),
			Suggestion::PRO => s("Vente en magasin").($vat ? ' <small>'.s("HT").'</small>' : ''),
		};

	}

	/**
	 * Le libellé d'un champ de prix, que l'appelant pose au-dessus de lui juste après l'avoir rendu. Il ne se montre
	 * qu'au téléphone, où chaque champ dit le sien (décidé le 2026-12-26) : la tête de la grille est loin, et deux prix
	 * côte à côte se confondent. Le bureau garde ses têtes de colonne.
	 */
	public static function getPriceLabel(\util\FormUi $form, string $type, bool $vat): string {
		return '<label for="'.$form->getLastFieldId().'" class="form-control-label util-table-stack-card-only">'.self::getPriceName($type, $vat).'</label>';
	}

	private function isTracked(Quotation $eQuotation): bool {
		return (($eQuotation['tracked'] ?? FALSE) and ($eQuotation['trackable'] ?? FALSE));
	}

	/**
	 * Le prix vient-il des produits ? Une seule question, posée une fois : elle
	 * décide du libellé et de la couleur. Les séparer — le texte sur le suivi, la
	 * couleur sur l'état — donnait deux « d'après vos produits » de teintes
	 * différentes sur la même page.
	 */
	private function isFromProducts(Quotation $eQuotation, string $type): bool {
		return ($this->isTracked($eQuotation) or ($this->getState($eQuotation, $type)['state'] ?? NULL) === 'proposed');
	}

	private function getState(Quotation $eQuotation, string $type): ?array {
		return $eQuotation[($type === Suggestion::PRIVATE) ? 'statePrivate' : 'statePro'] ?? NULL;
	}

	/**
	 * Ce que la structure a déclaré, et rien d'autre. La proposition tirée des
	 * produits et des catalogues n'entre dans le champ que sous suivi
	 * automatique : ailleurs, un chiffre prérempli se lit comme un prix qu'on
	 * pratique, alors que c'est une moyenne entre produits que personne n'a
	 * jamais facturée. Elle reste affichée sous le champ.
	 *
	 * Un prix périmé reste dans son champ (décidé le 2026-12-26) : il change peu, et le confirmer suffit.
	 */
	private function getPrice(Quotation $eQuotation, string $type): ?float {

		$eSuggestion = $eQuotation[($type === Suggestion::PRIVATE) ? 'eQuotationSuggestionPrivate' : 'eQuotationSuggestionPro'];

		if($eSuggestion->notEmpty()) {
			return round((float)$eSuggestion['price'], 2);
		}

		if($this->isTracked($eQuotation)) {
			return $this->getProposal($eQuotation, $type);
		}

		return $this->isExpired($eQuotation, $type) ? round($this->getState($eQuotation, $type)['price'], 2) : NULL;

	}

	private function isExpired(Quotation $eQuotation, string $type): bool {
		return (($this->getState($eQuotation, $type)['state'] ?? NULL) === 'expired');
	}

	private function getProposal(Quotation $eQuotation, string $type): ?float {
		return $eQuotation[($type === Suggestion::PRIVATE) ? 'proposalPrivate' : 'proposalPro'];
	}

	/**
	 * L'ancienneté des deux prix d'une cotation quand ils sont périmés depuis le même jour : au téléphone, elle se lit une
	 * fois, à côté du nom, et non sous chaque champ.
	 */
	private function getExpiredTogether(Quotation $eQuotation): ?string {

		if(
			$this->isTracked($eQuotation) or
			$this->isExpired($eQuotation, Suggestion::PRIVATE) === FALSE or
			$this->isExpired($eQuotation, Suggestion::PRO) === FALSE or
			$this->getState($eQuotation, Suggestion::PRIVATE)['age'] !== $this->getState($eQuotation, Suggestion::PRO)['age']
		) {
			return NULL;
		}

		return $this->getPriceState($eQuotation, Suggestion::PRIVATE, $this->getPrice($eQuotation, Suggestion::PRIVATE));

	}

	private function getPriceCell(\util\FormUi $form, Quotation $eQuotation, string $type, bool $vat, bool $expiredTogether): string {

		$state = $this->getState($eQuotation, $type);
		$tracked = $this->isTracked($eQuotation);
		$origin = $this->isFromProducts($eQuotation, $type);

		// L'état de confirmation n'habille pas un prix suivi : le vert dit « confirmé
		// et frais », or ce prix-là ne se confirme pas, il se recalcule. Deux lignes
		// portant la même mention « d'après vos produits » se retrouvaient l'une
		// cerclée de vert, l'autre non, selon une horloge qui ne les concerne plus.
		$h = '<div class="quotation-price util-table-stack-field'.(($state === NULL or $tracked) ? '' : ' is-'.$state['state']).($origin ? ' is-origin' : '').($tracked ? ' is-tracked' : '').'">';

			$price = $this->getPrice($eQuotation, $type);

			$guard = $eQuotation[($type === Suggestion::PRIVATE) ? 'guardPrivate' : 'guardPro'] ?? NULL;

			// Le suivi automatique prend la main sur le prix : le champ se lit mais ne
			// se corrige plus. `readonly` et non `disabled` — un champ désactivé n'est
			// pas posté, et le prix disparaîtrait de la saisie suivante.
			$attributes = [
				'step' => '0.01',
				'min' => 0,
			];

			if($tracked) {
				$attributes['readonly'] = 'readonly';
				// La classe et non l'attribut : le champ prend l'allure d'un champ
				// désactivé du socle et reste posté.
				$attributes['class'] = 'disabled';
				// `readonly` bloque la frappe mais laisse le champ dans l'ordre de
				// tabulation, et un champ qu'on ne peut pas corriger n'a rien à y faire.
				$attributes['tabindex'] = '-1';
			} else {
				// Sélectionner au focus : le champ est prérempli, et corriger un prix
				// commence toujours par effacer ce qui s'y trouve.
				$attributes['onfocus'] = 'this.select()';
			}

			if($guard !== NULL) {
				$attributes['data-guard-min'] = $guard['min'];
				$attributes['data-guard-max'] = $guard['max'];
				// onchange et non oninput : à la frappe, le montant est incomplet à chaque
				// caractère — un prix de 12 € déclenche l'alerte au « 1 » et au « 2 »
				// avant de la retirer. L'avertissement porte sur une valeur saisie, pas
				// sur une valeur en cours de saisie.
				$attributes['onchange'] = 'QuotationSuggestion.checkPrice(this)';
			}

			$field = $form->number('price['.$eQuotation['id'].'_'.$type.']', $price, $attributes);

			$h .= self::getPriceLabel($form, $type, $vat);

			// data-wrapper : c'est lui que lime.js cherche pour poser le message d'erreur
			// sous le champ fautif (`[data-wrapper~="price[<cotation>_<canal>]"]`). Sans
			// lui, le fail nommé par buildIndex() retombe dans le bandeau global, qui
			// annonce « ce prix n'est pas valide » sans dire lequel — sur deux cent
			// cinquante-huit champs, autant ne rien dire.
			$h .= '<div class="quotation-price-field" data-wrapper="price['.$eQuotation['id'].'_'.$type.']">';

				// La baguette dans le champ lui-même : le prix suivi se distingue d'un prix
				// saisi au premier coup d'œil, sans avoir à relier la ligne à l'interrupteur
				// qui se trouve deux colonnes plus loin. Posée hors du flux, elle ne
				// déplace rien — l'entrée est de toute façon en lecture seule.
				if($tracked !== FALSE) {
					$h .= '<span class="quotation-price-magic">'.\Asset::icon('magic').'</span>';
				}

				$h .= $form->inputGroup(
					$field.
					// La mention de TVA est répétée sur chaque ligne : l'en-tête est loin
					// dès qu'on descend dans le tableau, et confondre un prix HT avec un
					// TTC fausse la saisie de vingt pour cent sans que rien ne le signale.
					// Au téléphone, le libellé du champ la porte.
					// L'unité après l'assiette : c'est elle qui décide du montant à saisir.
					// Un prix au kilo tapé sur une cotation à la pièce ne produit aucune
					// erreur, il fausse la médiane en silence.
					$form->unit('€ '.($vat ? '<small class="util-table-stack-table-only">'.($type === Suggestion::PRIVATE ? s("TTC") : s("HT")).'</small> ' : '').'<small class="color-muted">/ '.encode($eQuotation['unit']['short'] ?? $eQuotation['unit']['singular']).'</small>')
				);
			$h .= '</div>';

			// Le champ est vide mais ce que disent les produits n'est pas perdu : le
			// chiffre passe sous le champ, nommé pour ce qu'il est. Sans lui, la mention
			// « d'après vos produits » légendait une case vide.
			$text = $this->getPriceState($eQuotation, $type, $price);

			if($text !== '') {

				// Au téléphone ne reste sous le champ que ce qui le corrige ou le remplit, un prix périmé ou le montant tiré
				// des produits : la feuille de la cotation dit le reste.
				$card = ($expiredTogether === FALSE and (
					$price === NULL or
					$state['state'] === 'expired'
				));

				$h .= '<div class="quotation-price-state'.($card ? '' : ' util-table-stack-table-only').'">'.$text.'</div>';

			}

			// Sous la ligne du champ et non dedans, sinon le message se rangerait à
			// côté de l'unité. Posé vide et rempli par le JS — le rendre côté serveur
			// supposerait de connaître la valeur avant qu'elle soit saisie —, mais le
			// texte voyage depuis le serveur pour rester traduisible.
			// Deux textes et non un : « vérifiez votre saisie » ne dit pas dans quel sens
			// regarder, alors que c'est la seule chose qui aide — un zéro de trop et un
			// zéro de moins ne se relisent pas de la même façon.
			if($guard !== NULL) {
				$h .= '<div class="quotation-guard" '.
					'data-message-low="'.encode(s("Votre prix semble anormalement bas, vérifiez votre saisie.")).'" '.
					'data-message-high="'.encode(s("Votre prix semble anormalement haut, vérifiez votre saisie.")).'"></div>';
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce que le prix raconte de lui-même, sous le champ et dans la feuille de la cotation.
	 *
	 * Trois états et trois gestes : un prix confirmé n'appelle rien, un prix périmé
	 * demande d'être reconfirmé, un prix proposé attend qu'on le valide. Ce qui
	 * permet de s'organiser, c'est la durée **restante**, pas la date de la
	 * dernière confirmation — celle-ci se déduisait de l'autre et faisait lire deux
	 * durées là où une seule décide de quelque chose.
	 *
	 * `$price` est ce que le champ montre : sans prix, le montant tiré des produits s'écrit ici.
	 */
	private function getPriceState(Quotation $eQuotation, string $type, ?float $price): string {

		$state = $this->getState($eQuotation, $type);

		if($state === NULL) {
			return '';
		}

		$products = ($eQuotation['cQuotationProduct'] ?? new \Collection())->count();
		$origin = $this->isFromProducts($eQuotation, $type);
		$proposal = ($price === NULL) ? $this->getProposal($eQuotation, $type) : NULL;

		if($origin and $proposal !== NULL) {

			// Le prix que les produits donnent, quand il n'est pas dans le champ. Écrit
			// et non seulement annoncé : « d'après vos produits » sans le chiffre ne
			// dit pas ce qu'il y a à reprendre.
			return p(
				"{price} d'après votre produit",
				"{price} d'après vos produits",
				$products,
				['price' => \util\TextUi::money($proposal)]
			);

		} else if($origin) {

			return p("d'après votre produit", "d'après vos produits", $products);

		} else if($state['state'] === 'expired') {

			return '<span class="quotation-price-expired">'.s("périmé {age}", ['age' => $this->getDelay($state['age'])]).'</span>';

		} else {

			return s("valable {remaining}", [
				'remaining' => $this->getRemaining($state['remaining']),
			]);

		}

	}

	/**
	 * Une ancienneté en semaines dès qu'elle en fait une : « il y a 35 jours » se
	 * recompte de tête, « il y a 5 semaines » se lit.
	 */
	private function getDelay(int $days): string {

		if($days < 7) {
			return ($days <= 1) ? s("aujourd'hui") : s("il&nbsp;y&nbsp;a&nbsp;{value}&nbsp;jours", $days);
		}

		if($days < 60) {
			return p("il&nbsp;y&nbsp;a&nbsp;{value}&nbsp;semaine", "il&nbsp;y&nbsp;a&nbsp;{value}&nbsp;semaines", (int)round($days / 7));
		}

		return p("il&nbsp;y&nbsp;a&nbsp;{value}&nbsp;mois", "il&nbsp;y&nbsp;a&nbsp;{value}&nbsp;mois", (int)round($days / 30));

	}

	private function getRemaining(int $days): string {

		return ($days < 14) ?
			p("{value}&nbsp;jour", "{value}&nbsp;jours", $days) :
			p("{value}&nbsp;semaine", "{value}&nbsp;semaines", (int)round($days / 7));

	}

	/**
	 * Les filières de relevés que la structure renseigne.
	 *
	 * La date de réponse part avec le formulaire : c'est elle qui distingue « a
	 * choisi » de « pas encore demandé », une liste vide ne pouvant pas le dire.
	 */
	public function updateSettings(\structure\Structure $eStructure, \Collection $cSector, array $followed): \Panel {

		$eConfiguration = $eStructure->conf(Configuration::class);

		$form = new \util\FormUi();

		$h = $form->openAjax('/quotation/suggestion:doUpdateSettings', ['autocomplete' => 'off']);

			$h .= $form->hidden('id', $eConfiguration);
			$h .= $form->hidden('structure', $eStructure);
			$h .= $form->hidden('quotationSectorsAt', \Clock::datetime());

			$h .= $form->group(SectorUi::getFollowLabel(), SectorUi::getFollowField($form, $cSector, $followed));

			$h .= $form->dynamicGroup($eConfiguration, 'quotationAlert');

			$h .= $form->group(
				s("Région de référence"),
				$form->select('viewQuotationRegion', ['' => s("Déduite de mon code postal")] + QuotationSetting::getRegions(), $eStructure->getView('viewQuotationRegion') ?? '', ['required' => TRUE]),
				['wrapper' => 'viewQuotationRegion']
			);

			$h .= $form->group(content: $form->submit(s("Enregistrer")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-quotation-update',
			title: s("Paramétrer les relevés de prix"),
			body: $h
		);

	}

}
?>
