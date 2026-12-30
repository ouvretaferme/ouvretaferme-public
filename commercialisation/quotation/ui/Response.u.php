<?php
namespace quotation;

/**
 * La page de saisie d'un réseau : trois étapes, sans compte, sous le bandeau du réseau.
 *
 * Elle hérite du tunnel public plutôt que de le recopier. Les crochets de
 * `ContributeUi` suffisent à la distinguer — ses étapes, ses routes, ses champs
 * cachés, ses deux encarts —, et la grille des prix et ses garde-fous restent écrits
 * une seule fois. Deux tunnels qui rendent la même grille ne peuvent pas diverger
 * tant qu'ils la partagent.
 *
 * Trois différences avec le tunnel public, et elles viennent toutes du contrat : il
 * n'y a pas d'étape de filières (le réseau sait ce qu'il demande), la dernière étape
 * propose un compte au lieu de l'exiger, et la page porte le bandeau du réseau.
 */
class ResponseUi extends ContributeUi {

	public function __construct(
		protected \structure\Structure $eStructureCommunity = new \structure\Structure(),
		protected string $invitationToken = '',
		protected Response $eResponse = new Response(),
		protected \structure\Community $eCommunity = new \structure\Community(),
		protected Response $eResponseForm = new Response(),
		protected bool $isLogged = FALSE,
		protected Collect $eCollect = new Collect(),
		protected Collect $eCollectLink = new Collect(),
		protected \structure\Structure $eStructureProducer = new \structure\Structure(),
		protected \Collection $cStructureResponse = new \Collection(),
		protected int $pricesRequired = 1
	) {

		parent::__construct();

		\Asset::css('main', 'template-community.css');
		\Asset::css('quotation', 'response.css');
		\Asset::js('quotation', 'response.js');

	}

	/**
	 * Des adresses absolues : la page vit sur le domaine des réseaux, et ces liens partent dans des
	 * e-mails, dans le presse-papiers depuis `www` et dans le retour de connexion, qu'une adresse
	 * relative ramènerait sur `www` (`ConnectionLib::getDefaultRedirect()`).
	 */
	public static function urlCommunity(\structure\Community $eCommunity): string {
		return \structure\CommunityUi::url($eCommunity).'/releves-de-prix';
	}

	/**
	 * L'adresse publique d'une collecte, celle que le réseau diffuse et que portent ses e-mails.
	 */
	public static function urlCollect(\structure\Community $eCommunity, Collect $eCollect): string {
		return self::urlCommunity($eCommunity).'/'.$eCollect['hash'];
	}

	public static function urlInvitation(\structure\Community $eCommunity, string $token): string {
		return self::urlCommunity($eCommunity).'/invitation/'.$token;
	}

	public static function urlResponse(\structure\Community $eCommunity, string $token): string {
		return self::urlCommunity($eCommunity).'/reponse/'.$token;
	}

	/**
	 * Le titre d'une étape, sous celui de la page qui nomme déjà le réseau.
	 */
	public function getHeader(string $title, string $subtitle = ''): string {
		return '<h2>'.$title.'</h2>'.(($subtitle === '') ? '' : '<p class="color-muted mb-2">'.$subtitle.'</p>');
	}

	/**
	 * L'URL d'une étape, sur le lien par lequel on est entré.
	 *
	 * Le jeton reste dans le chemin d'une étape à l'autre : sans lui, revenir en arrière
	 * ferait perdre la réponse qu'on est en train de compléter. La collecte suit, dans le chemin
	 * sur son propre lien et en paramètre sur un lien personnel, dont la forme ne change pas :
	 * c'est elle qui dit quelle grille la page rend. Sans collecte, l'étape retombe sur l'adresse
	 * du réseau, qui dit qu'aucun relevé n'est en cours : un retour arrière après la clôture y mène.
	 */
	public static function urlStep(\structure\Community $eCommunity, string $invitationToken, string $responseToken, string $step, Collect $eCollect, \structure\Structure $eStructureProducer = new \structure\Structure()): string {

		if($invitationToken !== '') {
			return self::withCollect(self::urlInvitation($eCommunity, $invitationToken).'?step='.$step, $eCollect);
		}

		if($responseToken !== '') {
			return self::withCollect(self::urlResponse($eCommunity, $responseToken).'?step='.$step, $eCollect);
		}

		if($eCollect->empty()) {
			return self::urlCommunity($eCommunity).'?step='.$step;
		}

		return self::urlCollect($eCommunity, $eCollect).'?step='.$step.($eStructureProducer->notEmpty() ? '&structure='.$eStructureProducer['id'] : '');

	}

	/**
	 * La collecte posée en paramètre sur un lien personnel, qui ne la porte pas dans son chemin.
	 *
	 * Une réponse garde son lien après la fin de sa collecte, pour relire l'écran « Envoyé » : il
	 * n'a alors plus de collecte à nommer.
	 */
	public static function withCollect(string $url, Collect $eCollect): string {

		if($eCollect->empty()) {
			return $url;
		}

		return $url.(str_contains($url, '?') ? '&' : '?').'collect='.$eCollect['hash'];

	}

	/**
	 * Trois étapes et non quatre. La filière ne se demande pas : un réseau propose ses
	 * cotations, pas un catalogue à trier. Et « Votre compte » devient « Envoyé »,
	 * parce que les prix sont enregistrés avant qu'on parle de compte.
	 */
	protected function getStepList(): array {

		return [
			'prices' => s("Vos prix"),
			'structure' => s("Votre ferme"),
			'done' => s("Envoyé"),
		];

	}

	/**
	 * Les liens d'étape portent la collecte du lien, même terminée, que `$eCollectLink` reçoit de la
	 * page : `$eCollect`, celle dont l'écran rend la grille, est vide après la clôture.
	 */
	protected function getStepUrl(string $step): string {
		return self::urlStep($this->eCommunity, $this->invitationToken, $this->getResponseToken(), $step, $this->eCollectLink, $this->eStructureProducer);
	}

	protected function getResponseToken(): string {
		return $this->eResponse->notEmpty() ? $this->eResponse['token'] : '';
	}

	protected function getAction(string $action): string {
		return self::urlCommunity($this->eCommunity).':'.$action;
	}

	/**
	 * Le jeton voyage avec les prix, à la place des filières du tunnel public : l'adresse de
	 * l'action nomme le réseau, le jeton dit pour quelle réponse on écrit, et une page publique
	 * n'a pas de session à interroger.
	 *
	 * La collecte voyage avec lui, et pour une raison plus dure : elle borne la grille, et
	 * `ResponseLib::updatePrices()` ferme tout prix que la grille qu'elle reçoit ne porte pas.
	 * Une grille bornée à l'affichage et entière à l'écriture effacerait donc les prix des
	 * filières que la ferme n'a pas vues.
	 */
	protected function getPricesHidden(\util\FormUi $form, array $sectors): string {
		return $this->getTokenHidden($form).$this->getCollectHidden($form).$this->getStructureProducerHidden($form);
	}

	/**
	 * Les mêmes à l'étape 2, et pour les mêmes raisons : sans le jeton, une réponse arrivée par
	 * un lien personnel perdrait son invitation ; sans la collecte, c'est l'étape qui écrit
	 * enfin les prix rangés par la précédente qui repartirait sur une autre grille, et
	 * n'écrirait rien de ce qui a été saisi.
	 */
	protected function getStructureHidden(\util\FormUi $form): string {
		return $this->getTokenHidden($form).$this->getCollectHidden($form).$this->getStructureProducerHidden($form);
	}

	/**
	 * La ferme et ce que l'écran a dit de son partage (`getNotice()`), que l'écriture confronte à ce qu'elle relit.
	 */
	protected function getStructureProducerHidden(\util\FormUi $form): string {

		if($this->eStructureProducer->empty()) {
			return '';
		}

		return $form->hidden('structure', $this->eStructureProducer).$form->hidden('sharing', $this->eStructureProducer['sharing']);

	}

	/**
	 * La collecte dont le formulaire a rendu la grille : l'écriture ne connait qu'elle
	 * (`CollectLib::getForWrite()`), et un envoi qui ne la nomme pas est refusé.
	 */
	protected function getCollectHidden(\util\FormUi $form): string {
		return $form->hidden('collect', $this->eCollect['hash']);
	}

	protected function getTokenHidden(\util\FormUi $form): string {

		$h = '';

		// Le nom du champ dit de quel jeton il s'agit : la page ne les distingue pas
		// autrement, et deux jetons de trente caractères se ressemblent trait pour trait.
		if($this->invitationToken !== '') {
			$h .= $form->hidden('invitation', $this->invitationToken);
		} else if($this->eResponse->notEmpty()) {
			$h .= $form->hidden('response', $this->eResponse['token']);
		}

		return $h;

	}

	/**
	 * Le raccourci du compte, réécrit : sur la page d'un réseau, se connecter ne fait
	 * pas saisir depuis sa ferme. La réponse reste celle du réseau, et le compte ne
	 * donne que son adresse à l'étape suivante.
	 *
	 * La connexion ramène sur la grille du lien par lequel on est entré, par `redirect`
	 * que `ConnectionLib::getDefaultRedirect()` lit après `log:in`. Les prix déjà tapés
	 * attendent en session : `ConnectionLib::doLogIn()` ne la vide que si une session
	 * utilisateur existait, ce que `Response` surveille.
	 */
	protected function getAccountNotice(): string {

		return '<p class="mb-2">'.s("Vous avez déjà un compte ? <link>Se connecter</link>", ['link' => '<a href="/user/log:form?redirect='.urlencode($this->getStepUrl('prices')).'">']).'</p>';

	}

	/**
	 * La même tête pour une ferme, un membre sans ferme et un visiteur : la consigne du réseau tant que rien n'est
	 * envoyé, les étapes quand il en reste une après les prix, puis le titre et la règle de saisie.
	 *
	 * Une réponse connue arrive par un lien qui la nomme et n'a plus qu'une étape à franchir : ni consigne, ni étapes,
	 * ni raccourci du compte.
	 */
	protected function getPricesIntro(array $prices, array $reachable): string {

		$isNew = ($this->eResponse->empty() and $this->eStructureProducer->empty());

		$h = '';

		if($this->eResponse->empty() and $this->isAnswered() === FALSE) {
			$h .= $this->getHelp();
		}

		if($isNew or $this->hasMissing()) {
			$h .= $this->getSteps('prices', $reachable);
		}

		if($isNew and $this->isLogged === FALSE) {
			$h .= $this->getAccountNotice();
		}

		if($this->eStructureProducer->notEmpty()) {
			$title = s("Vos prix · {value}", encode($this->eStructureProducer['name']));
		} else if($this->eResponse->notEmpty()) {
			$title = s("Vos prix · {value}", encode($this->eResponse['name']));
		} else {
			$title = s("Vos prix");
		}

		if($this->eResponse->notEmpty()) {
			$end = $this->getRestart('btn btn-outline-primary');
		} else if($this->cStructureResponse->count() > 1) {
			$end = $this->getStructureChoice();
		} else {
			$end = '';
		}

		$h .= \main\DesignUi::getTitle('h2', $title, $end);

		$rules = [];

		if($this->eResponse->notEmpty() and $prices !== []) {
			$rules[] = s("Vos prix du {date} sont préremplis.", ['date' => \util\DateUi::numeric($this->eResponse['updatedAt'], \util\DateUi::DATE)]);
		}

		if($this->isAnswered() === FALSE) {
			$rules[] = ($this->pricesRequired > 1) ?
				s("Renseignez au moins {value} prix, et laissez vide ce que vous ne vendez pas.", $this->pricesRequired) :
				s("Laissez vide ce que vous ne vendez pas.");
		} else if($this->pricesRequired > 1) {
			$rules[] = s("Gardez au moins {value} prix.", $this->pricesRequired);
		}

		if($rules !== []) {
			$h .= '<p class="color-muted mb-1">'.implode(' ', $rules).'</p>';
		}

		return $h;

	}

	/**
	 * La ferme a déjà envoyé ses prix à cette collecte : la grille sert à les corriger.
	 */
	protected function isAnswered(): bool {
		return ($this->eStructureProducer->notEmpty() and $this->eStructureProducer['answered']);
	}

	/**
	 * Les prix enregistrés, et jamais ceux qui attendent en session : un prix tapé reste à sa place dans la grille.
	 */
	protected function getPricesKnown(\Collection $cQuotation): \Collection {

		return $cQuotation->find(fn(Quotation $eQuotation) => (
			$eQuotation['eQuotationSuggestionPrivate']->notEmpty() or
			$eQuotation['eQuotationSuggestionPro']->notEmpty()
		));

	}

	protected function getPricesSubmit(\util\FormUi $form): string {
		return $form->submit($this->getPricesLabel(), ['class' => 'btn '.($this->isAnswered() ? 'btn-outline-primary' : 'btn-primary')]);
	}

	protected function getStructureChoice(): string {

		$h = '<a data-dropdown="bottom-end" class="btn btn-outline-primary dropdown-toggle">'.s("Changer de ferme").'</a>';
		$h .= '<div class="dropdown-list">';
			foreach($this->cStructureResponse as $eStructureResponse) {
				$h .= '<a href="'.$this->urlStructure($eStructureResponse).'" class="dropdown-item">'.encode($eStructureResponse['name']).'</a>';
			}
		$h .= '</div>';

		return $h;

	}

	protected function urlStructure(\structure\Structure $eStructureProducer): string {
		return self::urlCollect($this->eCommunity, $this->eCollect).'?structure='.$eStructureProducer['id'];
	}

	protected function hasMissing(): bool {
		return ($this->eStructureProducer->notEmpty() and $this->eStructureProducer['missing'] !== []);
	}

	/**
	 * L'étape « Votre ferme » d'une ferme qui a un compte : elle ne demande que ce qui lui manque
	 * (`ResponseLib::getMissingByPrices()`), et son bouton envoie les prix de la grille.
	 */
	public function getStructureMissing(array $missing, \Collection $cProductionOpening, int $prices, array $reachable = []): string {

		$form = new \util\FormUi(['firstColumnSize' => 40]);

		$h = $this->getSteps('structure', $reachable);

		$h .= '<div class="quotation-contribute-narrow">';

			$h .= $this->getHeader(encode($this->eStructureProducer['name']), $this->getStructureSubtitle($prices));

			$h .= $form->openAjax($this->getAction('doStructure'), ['class' => 'quotation-contribute-form']);

				if($missing !== []) {
					$h .= $form->asteriskInfo();
				}

				$h .= $this->getStructureHidden($form);

				if(in_array('legalCountry', $missing, TRUE)) {

					$h .= $form->dynamicGroup($this->eStructureProducer, 'legalCountry*', function(\PropertyDescriber $d) use ($missing) {

						$d->attributes = [
							'group' => is_array(\user\Country::form()),
						];

						if(in_array('legalPostcode', $missing, TRUE)) {
							$d->attributes['onchange'] = 'document.getElementById("quotation-contribute-postcode").style.display = '.json_encode(\user\UserSetting::COUNTRY_FRANCE).'.includes(parseInt(this.value, 10)) ? "" : "none";';
						}

						$d->after = \util\FormUi::info(s("Le pays de votre ferme ne pourra plus être modifié."));

					});

				}

				if(in_array('legalPostcode', $missing, TRUE)) {

					$h .= '<div id="quotation-contribute-postcode"'.($this->eStructureProducer->isFrance() ? '' : ' style="display: none"').'>';
						$h .= $form->dynamicGroup($this->eStructureProducer, 'legalPostcode*');
					$h .= '</div>';

				}

				if(in_array('organic', $missing, TRUE)) {

					$productions = $cProductionOpening->makeArray(fn(\reference\Production $eProduction) => \structure\ProductionUi::getById($eProduction['id']));

					$h .= $this->getStructureOrganic(
						$form,
						$this->eStructureProducer,
						p("L'atelier {productions} sera ajouté à votre ferme.", "Les ateliers {productions} seront ajoutés à votre ferme.", count($productions), ['productions' => '<b>'.implode(', ', $productions).'</b>'])
					);

				}

				$h .= $this->getNotice();

				$h .= '<div class="quotation-contribute-buttons">';
					$h .= $form->submit(s("Envoyer mes prix"), ['class' => 'btn btn-primary']);
				$h .= '</div>';

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	protected function getPricesNotice(): string {
		return ($this->eStructureProducer->empty() or $this->hasMissing()) ? '' : $this->getNotice();
	}

	/**
	 * Ce que l'envoi change pour la ferme au-delà de ses prix, au-dessus du bouton qui le fait. L'écriture relit l'état
	 * dont il parle et refuse un envoi qui n'est pas passé par sa phrase (`ResponseLib::answerStructure()`).
	 *
	 * Les ateliers et leurs surfaces sont sur la fiche de la ferme, que l'équipe d'un réseau lit toujours et ses autres
	 * membres seulement si la ferme l'a ouverte.
	 */
	protected function getNotice(): string {

		$arguments = [
			'farm' => encode($this->eStructureProducer['name']),
			'network' => encode($this->eStructureCommunity['name']),
		];

		$notices = [];

		if($this->eStructureProducer['sharing'] === CollectLib::SHARING_NONE) {

			$notices[] = s("En envoyant vos prix, vous partagez {farm} avec {network}.", $arguments).' '.
				(($this->eStructureProducer['profileVisibility'] === \structure\Structure::NONE) ?
					s("Ses membres verront le nom et le lieu de votre ferme. Son équipe verra aussi ses ateliers, ses surfaces et son système de culture.") :
					s("Ses membres verront le nom et le lieu de votre ferme, ainsi que ses ateliers et leurs surfaces.")).' '.
				s("Votre plan de culture reste fermé.");

		} else if($this->eStructureProducer['sharing'] === CollectLib::SHARING_STOPPED) {
			$notices[] = s("Votre ferme a arrêté de transmettre ses prix au réseau {network}. En les envoyant, vous recommencez à les transmettre.", $arguments);
		}

		if($this->eStructureProducer['consentData'] !== TRUE) {
			$notices[] = s("Vos prix entrent, agrégés, dans les relevés de prix du réseau {network}.", $arguments);
		}

		return $notices === [] ? '' : '<p class="mt-2 mb-0">'.implode('<br/>', $notices).'</p>';

	}

	/**
	 * Le réseau ne lit pas les données régionales de la mercuriale générale : l'étape ne
	 * parle que de ce qui est envoyé.
	 */
	protected function getStructureSubtitle(int $prices): string {
		return p("Votre prix est prêt à être envoyé.", "Vos {value} prix sont prêts à être envoyés.", $prices);
	}

	protected function getPostcodeHelp(): string {
		return s("{value} n'en voit que votre département.", encode($this->eStructureCommunity['name']));
	}

	protected function isPostcodeRequired(): bool {
		return TRUE;
	}

	/**
	 * Un réseau connaît ses fermes : sa page ne leur demande pas de SIRET.
	 */
	protected function hasSiret(): bool {
		return FALSE;
	}

	/**
	 * L'adresse qui reçoit le lien de modification à chaque envoi. Elle vient d'une réponse
	 * et non de la ferme du formulaire : c'est une colonne de `quotation\Response`.
	 */
	protected function getStructureEmail(\util\FormUi $form): string {

		return $form->dynamicGroup($this->eResponseForm, 'email*', function(\PropertyDescriber $d) {
			$d->after = \util\FormUi::info(s("{value} voit cette adresse, qui reçoit le lien pour modifier vos prix.", encode($this->eStructureCommunity['name'])));
		});

	}

	/**
	 * Le consentement que le compte donne dans le tunnel public, et qui ne parle ici que
	 * du réseau : une réponse sans compte n'entre pas dans la mercuriale générale. Le
	 * bouton dit ce qu'il fait, ce formulaire enregistre la réponse.
	 */
	protected function getStructureSubmit(\util\FormUi $form): string {

		$label = s("J'accepte que mes prix entrent, agrégés, dans les relevés de prix du réseau {value}", encode($this->eStructureCommunity['name']));

		$h = $form->group(
			content: $form->checkbox('consent', 1, ['callbackLabel' => fn($input) => $input.'<span>'.$label.' '.\util\FormUi::asterisk().'</span>'])
		);

		$h .= '<div class="quotation-contribute-buttons">';
			$h .= $form->submit(s("Envoyer mes prix"), ['class' => 'btn btn-primary']);
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le code postal et l'e-mail disent chacun sous leur champ qui les lit.
	 */
	protected function getStructureInfo(): string {
		return '<p>'.s("Ces informations ne sont jamais publiées.").'</p>';
	}

	/**
	 * Une ferme à qui rien ne manque envoie ses prix, puis ses corrections. Une réponse sans compte déjà connue confirme
	 * les siens, une neuve continue vers son identité.
	 */
	protected function getPricesLabel(): string {

		if($this->hasMissing()) {
			return s("Renseigner ma ferme");
		}

		if($this->eStructureProducer->notEmpty()) {
			return $this->isAnswered() ? s("Envoyer mes corrections") : s("Envoyer mes prix");
		}

		return $this->eResponse->notEmpty() ? s("Confirmer mes prix") : s("Renseigner ma ferme");

	}

	/**
	 * Le geste qui rend la page à quelqu'un d'autre : une ferme qui n'est pas celle que
	 * l'écran nomme, ou la même sur un poste partagé.
	 *
	 * Il ramène sur le lien de la collecte, et `origin=restart` dit au navigateur d'y
	 * oublier le jeton qu'il retenait. C'est le serveur qui commande cet oubli, et non un
	 * écouteur posé sur le lien : un délégué de clic passerait avant ou après celui de la
	 * navigation ajax selon l'ordre où les deux fichiers ont été chargés.
	 */
	private function getRestart(string $class): string {
		return '<a href="'.self::urlCollect($this->eCommunity, $this->eCollect).'?origin=restart" class="'.$class.'">'.s("Recommencer de zéro").'</a>';
	}

	/**
	 * Le bandeau du réseau, celui de ses propres écrans, dans sa variante sans onglets
	 * (`is-public`, `template-community.css`) : le logo, le nom et ce que la page recueille
	 * (banc 3A de la planche).
	 *
	 * Sans logo, le nom reprend le bord : `StructureUi::getRealLogo()` rendrait un carré vide
	 * de la taille du logo, et le nom glisserait sans rien devant.
	 */
	public function getBanner(): string {

		$h = '<div class="community-header is-public"'.\structure\StructureUi::getCommunityColorStyle($this->eStructureCommunity).'>';

			$h .= '<div class="container">';

				$title = '<div>';
					$title .= '<h1>'.encode($this->eStructureCommunity['name']).'</h1>';
					$title .= '<div>'.s("Relevés de prix des fermes du réseau").'</div>';
				$title .= '</div>';

				if($this->eStructureCommunity['logo'] === NULL) {
					$h .= $title;
				} else {
					$h .= \main\DesignUi::getVignette('div', \structure\StructureUi::getRealLogo($this->eStructureCommunity, '4rem'), $title);
				}

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * La collecte du lien, sous le bandeau du réseau, et la réponse que la personne y a donnée. Terminée et sans réponse,
	 * elle n'a que son nom : le bloc qui suit dit qu'elle est terminée (`getNoCollect()`).
	 */
	public function getCollectHeader(?string $answeredAt): string {

		if($this->eCollectLink->empty()) {
			return '';
		}

		return \main\DesignUi::getPageHeader(
			encode($this->eCollectLink['name']),
			state: ($answeredAt === NULL and $this->eCollectLink->isOpen() === FALSE) ? '' : new CollectUi()->getAnswerState($this->eCollectLink, $answeredAt),
			level: 2
		);

	}

	/**
	 * L'accès aux relevés sur la page d'un réseau qui propose aussi des formations
	 * (`structure/communityAddress.p.php`) : le contenu d'abord, la saisie des prix ensuite.
	 *
	 * Rien sans collecte ouverte au public : le bouton mènerait à une page qui ne demande rien.
	 */
	public static function getCommunityAccess(\structure\Community $eCommunity, Collect $eCollect): string {

		if($eCollect->empty()) {
			return '';
		}

		$h = \main\DesignUi::getTitle('h2', s("Relevés de prix"), class: 'mt-2');

		$h .= '<div class="util-cards util-cards-2">';
			$h .= '<a href="'.self::urlCollect($eCommunity, $eCollect).'" class="util-deck">';
				$h .= \main\DesignUi::getDeckHeadVisual('', s("Donner vos prix de vente"), s("Ils comptent dans le relevé en cours du réseau."), 'chevron-right');
			$h .= '</a>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le nœud que lit la mémoire d'appareil (`response.js`), et rien d'autre : le JS
	 * n'interprète jamais l'adresse, c'est le serveur qui dit ce qu'il y a à faire.
	 *
	 * Trois ordres, un seul à la fois. Sur une réponse résolue, retenir son jeton — ce qui
	 * vaut pour le lien personnel d'une invitation comme pour le lien de retour, et repousse
	 * l'oubli d'un an à chaque passage. Sur le lien de la collecte, ramener sur la réponse retenue
	 * s'il y en a une, le gabarit portant la place du jeton. Sur « Recommencer de zéro »,
	 * oublier.
	 *
	 * ⚠️ Un lien personnel encore sans réponse ne donne aucun ordre. Il nomme déjà quelqu'un,
	 * et une mémoire d'appareil qui l'emporterait sur lui enverrait la ferme invitée sur la
	 * réponse d'une autre : deux fermes d'un même réseau partagent parfois un poste.
	 */
	public function getMemory(bool $forget): string {

		if($forget) {
			$order = ' data-forget="1"';
		} else if($this->eResponse->notEmpty()) {
			$order = ' data-token="'.encode($this->eResponse['token']).'"';
		} else if($this->invitationToken === '') {
			$order = ' data-recognize="'.encode(self::withCollect(self::urlResponse($this->eCommunity, '__token__').'?origin=device', $this->eCollect)).'"';
		} else {
			return '';
		}

		return '<div id="quotation-response-memory" class="hide" data-community="'.$this->eStructureCommunity['id'].'"'.$order.'></div>';

	}

	/**
	 * Ce que rend la page quand aucune collecte ouverte ne demande de prix : le lien nomme une
	 * collecte terminée, ou le réseau n'en tient aucune qui vise celui qui arrive.
	 *
	 * Le premier texte est écrit depuis ce que le producteur sait, et non depuis le vocabulaire
	 * du réseau : il a reçu un lien et on lui demandait ses prix, « collecte » est le mot que le
	 * réseau emploie pour organiser sa demande, pas celui qu'il a lu.
	 */
	public function getNoCollect(bool $closed): string {

		return \main\DesignUi::getBlockEmpty($closed ?
			s("Ce relevé de prix est terminé") :
			s("{value} ne relève pas de prix en ce moment", encode($this->eStructureCommunity['name']))
		);

	}

	/**
	 * Une collecte ouverte sans prix à demander : la raison prend la place de la grille, sous la consigne du réseau.
	 */
	public function getMissing(): string {
		return $this->getHelp().new CollectUi()->getMissingMember($this->eStructureCommunity, $this->eCollect);
	}

	/**
	 * Le compte d'une ferme pour laquelle il ne peut pas répondre : un administrateur de cette ferme le fait, ou la
	 * collecte ne la demande pas. Une réponse sans compte compterait la première une seconde fois.
	 */
	public function getStructureClosed(\Collection $cStructureMember, \Collection $cStructureOutside): string {

		if($cStructureMember->notEmpty()) {
			return \main\DesignUi::getBlockEmpty(
				p("Votre ferme fait partie du réseau {network}", "Vos fermes font partie du réseau {network}", $cStructureMember->count(), ['network' => encode($this->eStructureCommunity['name'])]),
				($cStructureMember->count() === 1) ?
					s("Seul un administrateur de la ferme {value} peut envoyer ses prix.", encode($cStructureMember->first()['name'])) :
					s("Seuls les administrateurs de ces fermes peuvent envoyer leurs prix.")
			);
		}

		return \main\DesignUi::getBlockEmpty(
			s("Hors collecte"),
			p("Cette collecte ne concerne pas votre ferme.", "Cette collecte ne concerne pas vos fermes.", $cStructureOutside->count())
		);

	}

	/**
	 * Le mot d'accueil du formulaire : celui de la collecte qui appelle, sinon celui que le
	 * réseau a écrit une fois pour toutes.
	 *
	 * Jamais les deux : une collecte qui se donne la peine d'écrire à ses fermes dit ce
	 * qu'elle attend d'elles, et le mot du réseau redirait la même chose à côté. Rien du tout
	 * si aucun des deux n'existe, un encart vide au-dessus de la grille disant qu'il manque
	 * quelque chose.
	 *
	 * La description d'une collecte est un texte simple, saisi dans le panneau d'ouverture, là
	 * où le mot du réseau porte le XML de l'éditeur.
	 */
	protected function getHelp(): string {

		// Le corps est un texte libre du réseau, sans titre ni mascotte.
		if($this->eCollect['description'] !== NULL) {
			return \main\DesignUi::getWelcome('', \util\TextUi::multiline($this->eCollect['description']), '', class: 'mb-2');
		}

		// `->empty()` d'abord : sur un groupe sans ligne `Community`, lire la propriété rend NULL
		// **avec un warning**, qui suffit à casser le JSON d'une réponse ajax en dev.
		if($this->eCommunity->empty() or $this->eCommunity['quotationHelp'] === NULL) {
			return '';
		}

		return \main\DesignUi::getWelcome('', new \editor\EditorUi()->value($this->eCommunity['quotationHelp']), '', class: 'mb-2');

	}

	/**
	 * Ce que voit une ferme que son navigateur a reconnue : qui elle est, ce qu'elle a
	 * déjà déclaré, et le choix entre reprendre et repartir.
	 *
	 * On le lui demande plutôt que de rouvrir sa grille directement : un jeton retenu par
	 * un navigateur n'est pas une connexion, et un poste partagé doit pouvoir démentir
	 * avant que l'écran ne montre des prix.
	 *
	 * Le nom et le compte de prix viennent du serveur, qui a résolu le jeton : le JS n'a
	 * fait que ramener ici, il ne lit rien de la réponse.
	 */
	public function getRecognized(int $prices): string {

		$date = \util\DateUi::numeric($this->eResponse['updatedAt'], \util\DateUi::DATE);

		$h = $this->getHeader(
			s("Vous avez déjà répondu"),
			s("Vous avez répondu depuis cet appareil pour <b>{value}</b> le {date}.", ['value' => encode($this->eResponse['name']), 'date' => $date])
		);

		$h .= \main\DesignUi::getFiguresLine([
			\main\DesignUi::getFiguresLineItem(encode($this->eResponse['name']), s("Ferme")),
			\main\DesignUi::getFiguresLineItem((string)$prices, s("Prix déjà déclarés"))
		], 'mb-2');

		// Une réponse sans prix n'a rien à reprendre, et l'inviter à le faire ne voudrait
		// rien dire. Le fait se dit sans nommer qui a vidé la grille : la ferme peut
		// s'être retirée elle-même, le réseau peut l'avoir retirée (`ResponseLib::delete()`).
		if($prices === 0) {
			$title = s("Renseigner vos prix");
			$text = s("Vous n'avez aucun prix en cours dans les relevés du réseau {value}.", encode($this->eStructureCommunity['name']));
		} else {
			$title = s("Reprendre vos prix du {date}", ['date' => $date]);
			$text = s("Vos prix sont repris tels que vous les aviez laissés.");
		}

		$buttons = '<a href="'.self::withCollect(self::urlResponse($this->eCommunity, $this->eResponse['token']), $this->eCollect).'" class="btn btn-primary">'.(($prices === 0) ? s("Renseigner mes prix") : s("Reprendre mes prix")).'</a>';
		$buttons .= $this->getRestart('btn btn-outline-primary');

		$h .= \main\DesignUi::getBlockEmpty($title, $text, $buttons, cta: TRUE);

		return $h;

	}

	public function getJoin(\Collection $cStructureJoin): string {

		$network = encode($this->eStructureCommunity['name']);

		if($cStructureJoin->count() === 1) {
			$line = s("Votre ferme {farm} rejoindra le réseau {network}.", ['farm' => encode($cStructureJoin->first()['name']), 'network' => $network]);
		} else {
			$line = s("Vous choisirez la ferme qui rejoindra le réseau {network}.", ['network' => $network]);
		}

		$gesture = '<div class="color-muted">'.$line.'</div>';
		$gesture .= '<a data-ajax="'.$this->getAction('doJoin').'" post-collect="'.$this->eCollect['hash'].'" class="btn btn-primary btn-lg">'.s("Rejoindre et répondre").'</a>';
		$gesture .= '<a href="'.$this->getStepUrl('prices').'&rejoindre=non" class="btn btn-outline-primary btn-lg">'.s("Répondre sans rejoindre").'</a>';

		$h = '<div class="quotation-contribute-narrow">';
			$h .= \structure\InviteUi::getCard($this->eStructureCommunity, $network, s("Rejoignez {value} et répondez depuis votre ferme", $network), [], $gesture);
		$h .= '</div>';

		return $h;

	}

	/**
	 * Une réponse sans compte est envoyée (`$sent`). Le compte se propose à qui n'en a pas, après son premier envoi, et ne
	 * promet rien des prix : une réponse appartient au réseau, et un compte ne la reprend pas.
	 */
	public function getSent(int $prices, string $sent): string {

		$arguments = [
			'network' => encode($this->eStructureCommunity['name']),
			'email' => encode($this->eResponse['email']),
		];

		// La personne relit cet écran par son lien après la fin de la collecte, où plus rien ne se corrige
		$isOpen = $this->eCollect->notEmpty();

		if($isOpen) {
			$arguments['date'] = \util\DateUi::numeric($this->eCollect['endsAt'], \util\DateUi::DAY_MONTH);
		}

		if($prices === 0) {
			$text = s("Vos prix sont retirés, ils ne compteront pas dans le prochain relevé du réseau {network}.", $arguments);
		} else if($isOpen === FALSE) {
			$text = p("Votre prix est envoyé à {network}.", "Vos {value} prix sont envoyés à {network}.", $prices, $arguments);
		} else if($sent === ResponseLib::SENT_CORRECTED) {
			$text = s("Vos corrections sont envoyées à {network}. Vous pouvez en envoyer d'autres jusqu'au {date}, ici ou par le lien envoyé à {email}.", $arguments);
		} else {
			$text = p("Votre prix est envoyé à {network}. Vous pouvez le corriger jusqu'au {date}, ici ou par le lien envoyé à {email}.", "Vos {value} prix sont envoyés à {network}. Vous pouvez les corriger jusqu'au {date}, ici ou par le lien envoyé à {email}.", $prices, $arguments);
		}

		$h = '<div class="util-block-success mb-2">';

			$h .= '<p>'.$text.'</p>';

			if($isOpen) {
				$h .= '<a href="'.self::withCollect(self::urlResponse($this->eCommunity, $this->eResponse['token']), $this->eCollect).'" class="btn btn-outline-primary">'.(($prices === 0) ? s("Renseigner mes prix") : s("Revoir mes prix")).'</a>';
			}

		$h .= '</div>';

		if($this->isLogged === FALSE and $sent === ResponseLib::SENT_NEW) {
			$h .= \main\DesignUi::getActionCard(
				NULL,
				s("Votre ferme sur {siteName}"),
				s("Avec un compte, créez votre ferme ou rejoignez celle de votre équipe."),
				'<a href="'.\Lime::getUrl().'/inscription/producteur" class="btn btn-outline-primary">'.s("Créer un compte").'</a>'
			);
		}

		return $h;

	}

	/**
	 * Ce qui remplace la grille d'une ferme sur la page publique, une fois ses prix envoyés. Les revoir se fait ici : sa
	 * page de prix est fermée à une ferme qui ne partage pas ses données avec Ouvretaferme.
	 */
	public function getStructureSent(int $prices, string $sent, bool $contributor): string {

		$button = '<a href="'.$this->urlStructure($this->eStructureProducer).'" class="btn btn-outline-primary">'.(($prices === 0) ? s("Renseigner mes prix") : s("Revoir mes prix")).'</a>';

		return $this->getSentBlock($prices, $sent, $contributor, $button).$this->getSharingData();

	}

	/**
	 * Ce que l'envoi d'une ferme a fait (`ResponseLib::SENT_*`), et ce qui lui manque pour lire les prix des autres
	 * producteurs (`SubmissionLib::isContributor()`, `$contributor`) quand elle partage ses données.
	 */
	public function getSentBlock(int $prices, string $sent, bool $contributor, string $button = ''): string {

		$arguments = [
			'farm' => encode($this->eStructureProducer['name']),
			'network' => encode($this->eStructureCommunity['name']),
			'date' => \util\DateUi::numeric($this->eCollect['endsAt'], \util\DateUi::DAY_MONTH),
		];

		$h = '<div class="util-block-success mb-2">';

			if($prices === 0) {
				$h .= '<p>'.s("Les prix de votre ferme {farm} sont retirés, ils ne compteront pas dans le prochain relevé du réseau {network}.", $arguments).'</p>';
			} else if($sent === ResponseLib::SENT_CORRECTED) {
				$h .= '<p>'.s("Vos corrections sont envoyées à {network}. Vous pouvez en envoyer d'autres jusqu'au {date}.", $arguments).'</p>';
			} else {
				$h .= '<p>'.p("Votre prix est envoyé à {network}. Vous pouvez le corriger jusqu'au {date}.", "Vos {value} prix sont envoyés à {network}. Vous pouvez les corriger jusqu'au {date}.", $prices, $arguments).'</p>';
			}

			if($sent === ResponseLib::SENT_SHARED) {
				$h .= '<p>'.s("Votre ferme {farm} est maintenant partagée avec le réseau.", $arguments).'</p>';
			}

			$h .= $button;

		$h .= '</div>';

		if($prices > 0 and $contributor === FALSE and $this->eStructureProducer['consentData'] === TRUE) {
			$h .= '<div class="util-block-info mb-2">'.s("Renseignez au moins {value} prix pour accéder aux prix des autres producteurs.", QuotationSetting::MINIMUM_PRICES).'</div>';
		}

		return $h;

	}

	/**
	 * Les prix d'une ferme qui ne partage pas ses données avec Ouvretaferme ne comptent que pour son réseau, et ceux des
	 * autres producteurs lui sont fermés (`SubmissionLib::enter()`).
	 */
	public function getSharingData(): string {

		if($this->eStructureProducer->empty() or $this->eStructureProducer['consentData'] === TRUE) {
			return '';
		}

		$buttons = '<a href="'.\Lime::getUrl().\structure\StructureUi::urlSharing($this->eStructureProducer).'" class="btn btn-outline-primary">'.s("Partager mes données anonymisées").'</a> ';

		$urlData = \main\SiteUi::getSitePage('data');

		if($urlData !== NULL) {
			$buttons .= '<a href="'.\Lime::getUrl().$urlData.'" target="_blank">'.s("Comment elles sont anonymisées").'</a>';
		}

		return '<div class="mt-2">'.\main\DesignUi::getActionCard(
			NULL,
			s("Voir les prix des autres producteurs"),
			s("Les relevés de prix de {siteName} sont réservés aux fermes qui partagent leurs données anonymisées."),
			$buttons
		).'</div>';

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Response::model()->describer($property, [
			'email' => s("Votre adresse e-mail"),
		]);

		switch($property) {

			case 'email' :
				$d->field = 'email';
				break;

		}

		return $d;

	}

}
?>
