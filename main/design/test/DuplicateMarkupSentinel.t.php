<?php
namespace design;

/**
 * Test-sentinelle : un élément que seuls les écrans étroits montrent (`hide-*-up`) ne s'ajoute plus dans un
 * fichier de présentation sans être déclaré.
 *
 * Une page n'a qu'un balisage aux trois largeurs, et seul le CSS change sa disposition (décidé le 2026-11-04,
 * skill ui, « Une liste et sa fiche au téléphone »). Un élément réservé aux écrans plus étroits qu'un palier est
 * presque toujours le second rendu d'un élément que le bureau montre en `hide-*-down` : la même date en colonne
 * puis en annotation, un tableau puis ses cartes, un geste dans une barre puis sous elle. Les deux rendus se
 * corrigent séparément, et leur écart ne se voit qu'à la largeur où l'on ne regarde pas. Un `hide-*-down` seul
 * est un retrait et reste libre.
 *
 * L'unité est la ligne d'un `.php` qui porte ou nomme une classe `hide-*-up`, hors ligne de commentaire et hors
 * fichier de test. L'existant est déclaré fichier par fichier, en nombre de lignes, et ne peut que baisser : il ne se
 * redresse pas en passant, un double se retire sur une ligne qu'on réécrit de toute façon. Une exception
 * (un geste propre au téléphone, un libellé raccourci que le CSS ne sait pas tirer du libellé entier, une barre
 * collée au bas de l'écran) se déclare deux fois : par un commentaire sur la ligne qui rend le second élément,
 * qui dit pourquoi le CSS ne peut pas déplacer le premier, et en montant le compte de son fichier ici, la même
 * raison en commentaire de l'entrée.
 *
 * La déclaration est prise le 2026-11-04 : `git grep -n -P '(?<![\w-])hide-(xxs|xs|sm|md|lg|xl|xxl|lateral)-up(?![\w-])'
 * origin/main -- '*.php'` rend 195 lignes à `f9b03bb68e`, dont une de commentaire
 * (`commercialisation/amap/ui/Customer.u.php`) et une de test (`framework/dev/test/CssSentinel.t.php`), qui ne
 * comptent pas, soit 193 lignes dans 97 fichiers. S'y ajoutent trois lignes dans trois fichiers, posées par des
 * hunks de l'arbre qui n'étaient pas poussés ce jour-là (`base/hr/ui/Teammate.u.php`, `base/structure/ui/Role.u.php`,
 * `main/design/ui/Design.u.php`) : leurs entrées partent avec ces hunks. Seuls les fichiers que git suit sont lus
 * (`\dev\SentinelLib::getFiles()`).
 *
 * Ce qu'elle ne voit pas, et qui reste à la relecture (skill ui, contrôle sur le diff) :
 * - la paire elle-même : elle compte les éléments réservés aux écrans étroits, pas les jumeaux, donc un double
 *   dont le rendu du téléphone ne porte aucune classe `hide-*-up`, ou qui reste visible aux deux largeurs, lui
 *   échappe ;
 * - un masquage écrit dans une feuille de package (`display: none` sous une `@media`) ;
 * - une classe venue d'ailleurs : assemblée en morceaux (`'hide-'.$size.'-up'`), rendue par une méthode d'un autre
 *   fichier, ou passée par une variable posée ailleurs ; posée par une variable du même fichier, elle se compte à
 *   la ligne qui l'écrit, pas aux lignes qui l'emploient ;
 * - le balisage écrit en JS, et un nœud que le script déplace ;
 * - une ligne de commentaire qui ne commence pas par `//`, `*` ou `/*` ;
 * - à l'inverse, un texte qui nomme la classe sans la poser (la présentation d'un composant) se compte comme une
 *   ligne qui la porte, et se déclare avec sa raison ;
 * - la qualité de la raison d'une exception, qui est un sens.
 *
 * Lancement : dev/test package=design file=DuplicateMarkupSentinel
 */
class DuplicateMarkupSentinelTest extends \dev\SentinelTest {

	const RULE = 'duplicateMarkup';

	const DECLARED = [
		// « Tout sélectionner » dans la barre de sélection : la case de tête du bureau est dans la tête du tableau, que la
		// liste cache au téléphone, et le CSS ne la sort pas de là vers une barre fixe.
		'accounting/account/ui/Account.u.php' => 1,
		'accounting/account/ui/Configuration.u.php' => 1,
		// « Voir l'immobilisation », en tête de la roue d'un bien financé au téléphone, que le bureau montre par le nom : la
		// roue y prend la place du chevron, et le CSS ne fait pas d'un nom une entrée de menu.
		'accounting/asset/ui/Allocation.u.php' => 1,
		// La grille du rapprochement manuel (CashflowUi::getChoice()) reprend le montant signé du téléphone, qui
		// remplace les deux colonnes Débit et Crédit. La liste des opérations est passée aux cartes du socle le 2026-11-29.
		// Une de plus le 2026-11-30 : « Tout sélectionner » dans la barre de sélection, au téléphone seulement, où les
		// cartes cachent leur case et la liste ses intertitres de mois, qui portent au bureau la case de leurs opérations.
		// Une de moins le même jour : la roue et le chevron de la feuille cèdent la place au lien de la page de l'opération.
		// Deux de plus le même jour : la table des écritures de la page d'une opération reprend le montant du téléphone de
		// la liste, une seule cellule par rang au lieu de Débit et Crédit, que la carte placerait à deux endroits.
		// Une de plus le 2026-12-01 : dans la table des rapprochements de cette page, la date de la colonne que le téléphone
		// masque revient devant la nature du rapprochement (`CashflowUi::getReadReconciliations()`) : le CSS ne passe pas
		// un contenu d'une cellule d'un tableau à une autre.
		'accounting/bank/ui/Cashflow.u.php' => 7,
		// Une le 2026-12-13 : dans « Rapprocher avec », le moyen de paiement de la colonne que le téléphone masque revient
		// sous la date, une même vente y paraissant une fois par moyen : le CSS ne passe pas un contenu d'une cellule d'un
		// tableau à une autre.
		'accounting/bank/ui/Reconciliation.u.php' => 1,
		// Deux de plus le 2026-12-01 : la table des opérations de la même transaction, sur la page d'une opération de
		// caisse, reprend le montant du téléphone des écritures d'une opération bancaire, une seule cellule par rang au
		// lieu de Débit et Crédit, que la carte placerait à deux endroits.
		'accounting/cash/ui/Cash.u.php' => 7,
		// Deux le 2026-12-25 : dans les fenêtres de la file « À traiter », la date de la colonne que le téléphone masque revient
		// sous le tiers d'une vente et sous le libellé d'un virement : le CSS ne passe pas un contenu d'une cellule d'un
		// tableau à une autre.
		'accounting/cash/ui/Transaction.u.php' => 2,
		'accounting/financialYear/ui/ClosingAccrual.u.php' => 1,
		'accounting/financialYear/ui/ClosingDeferral.u.php' => 1,
		'accounting/financialYear/ui/ClosingPrivateShare.u.php' => 1,
		'accounting/financialYear/ui/ClosingSaleBreakdown.u.php' => 1,
		'accounting/financialYear/ui/ClosingSelection.u.php' => 1,
		// Une de plus le 2026-12-26 : dans la table des soldes à vérifier de la revue avant la clôture, le sens et le compte des
		// colonnes que le téléphone masque reviennent sous le nom du tiers : le CSS ne passe pas un contenu d'une cellule d'un
		// tableau à une autre.
		'accounting/financialYear/ui/FinancialYear.u.php' => 4,
		// Le numéro d'une facture électronique, dans sa colonne au bureau et sous le tiers au téléphone : la colonne part
		// au téléphone, et une cellule de table ne passe pas dans le sujet.
		'accounting/invoicing/ui/Invoicing.u.php' => 1,
		'accounting/journal/ui/Journal.u.php' => 4,
		'accounting/journal/ui/OperationRead.u.php' => 2,
		'accounting/journal/ui/Pattern.u.php' => 1,
		'accounting/loan/ui/Reading.u.php' => 1,
		'accounting/overview/ui/BalanceSheetModel.u.php' => 1,
		'accounting/overview/ui/IncomeStatement.u.php' => 1,
		'accounting/overview/ui/Sig.u.php' => 1,
		'accounting/preaccounting/ui/Import.u.php' => 1,
		// Deux de plus le 2026-12-28, à l'onglet des produits : le libellé d'un champ de la recherche, que le bureau tient dans
		// son texte de substitution, d'où le CSS ne le sort pas, et « Tout sélectionner » dans la barre de sélection, au
		// téléphone seulement, où les cartes cachent les cases et la tête du tableau.
		'accounting/preaccounting/ui/Preaccounting.u.php' => 3,
		// Le libellé du champ de compte d'un achat : au bureau, la tête du tableau le nomme pour tous les rangs, et la carte
		// n'a pas de tête.
		'accounting/preaccounting/ui/Purchase.u.php' => 1,
		// La date d'un rang de la table d'une suggestion (`ReconciliateUi::getElementLabel()`), que le téléphone montre sous
		// le libellé quand il masque sa colonne : le CSS ne passe pas un contenu d'une cellule d'un tableau à une autre.
		'accounting/preaccounting/ui/Reconciliate.u.php' => 1,
		'accounting/preaccounting/ui/Sale.u.php' => 1,
		'accounting/proof/ui/Asset.u.php' => 1,
		// Une de moins le 2026-11-29 : le chevron d'une ligne de la liste ne s'affiche plus que sur la carte, par
		// `util-table-stack-card-only`, et sort du compte. Une de plus le 2026-11-29 : « Tout sélectionner » dans la barre de sélection, au
		// téléphone seulement, où les rangs cachent leur case et où l'intertitre d'un groupe, quand la liste en porte, ne
		// montre la sienne qu'une fois un rang coché.
		// Une de plus le 2026-11-29 : le nom court des onglets du rapprochement manuel (`ProofUi::getTargets()`) sous
		// 576 px, qui n'est pas un morceau du nom entier : le CSS ne tire pas « Banque » de « Opérations bancaires ».
		// Une de plus le 2026-12-01 : sur la fiche, la pastille des écritures de la colonne Comptabilité, que le téléphone
		// masque, revient devant le libellé (`ProofUi::getOperationGroupRow()`) : le CSS ne passe pas un lien d'une cellule
		// d'un tableau à une autre.
		// Une de plus le 2026-12-08 : « Ajouter d'autres fichiers » au pied de la zone de dépôt, sous la pile, au
		// téléphone (`ProofUi::getDepositFoot()`), quand l'appel en tête de la zone le porte au bureau : l'appel disparaît
		// au téléphone, et le CSS ne passe pas un bouton de la tête de la zone à son pied.
		// Une de plus le 2026-12-14 : le menu « Modifier » de la barre de Nouveaux, au téléphone seulement
		// (`ProofUi::getBatchTodo()`), qui réunit les trois gestes que le bureau montre à plat : le CSS ne fait pas
		// d'un bouton de la barre un rang d'un menu déroulant.
		// Une de plus le 2026-12-22 : « Voir le justificatif » en tête de la roue d'un rang, au téléphone
		// (`ProofUi::getRowGear()`), que le bureau montre par l'œil du rang : la carte n'a pas la place des deux boutons,
		// et le CSS ne fait pas d'un bouton du rang une entrée de sa roue.
		'accounting/proof/ui/Proof.u.php' => 12,
		// Le « + » d'une étape, d'un Accordéon, d'Onglets ou d'un volet, et les gestes d'un bloc (Déplacer, flèches,
		// copie, corbeille), dans sa barre sous 768 px : ceux du bureau sont dans la rangée du plan, une autre
		// colonne que la grille ne rapproche pas du bloc, et que le téléphone n'affiche pas.
		'base/block/ui/Block.u.php' => 2,
		// Le crayon d'une ligne de l'onglet Absences (`AbsenceUi::getOpen()`), sans jumeau : au bureau, la roue porte
		// les gestes dans un menu, dont aucun lien n'ouvre le rang entier. Le CSS ne peut pas tirer de la roue le lien
		// qui couvre le rang.
		'base/hr/ui/Absence.u.php' => 1,
		// Le crayon d'une période de la fiche d'une personne (`PresenceUi`), sans jumeau : au téléphone son lien couvre
		// la carte entière, et le bouton Modifier du bureau ne le peut pas.
		'base/hr/ui/Presence.u.php' => 1,
		// Le chevron d'un rang de la synthèse mensuelle (`RecapUi::getTable()`), sans jumeau : au bureau, le nom ouvre
		// le même panneau, et la ligne ne se touche pas entière. Le rang du téléphone s'ouvre par ce même lien ; seule
		// l'icône s'ajoute, et elle vient du sprite (`Asset::icon()`), qu'un pseudo-élément ne sait pas poser.
		// Le chevron d'une ligne de l'onglet Personnes (`TeammateUi::getOpen()`), sans jumeau : au bureau, le nom
		// ouvre la même fiche, et la ligne ne se touche pas entière. Le CSS ne peut pas le tirer d'un lien voisin :
		// le nom d'une invitation n'en porte pas.
		// Une de plus le 2026-12-28 : le libellé court de la récupération des adresses dans la barre des contacts
		// (`ContactUi::getExportLink()`), « les e-mails » pour « les adresses e-mail », que le CSS ne tire pas du libellé entier.
		'base/mail/ui/Contact.u.php' => 2,
		// Le chevron d'une fiche de l'annuaire d'un réseau, membre ou personne suivie (`PersonUi::getDirectory()`), et celui
		// d'une ferme (`ProducerUi::getList()`), sans jumeau : au bureau, le nom ouvre la fiche sans couvrir le rang, qui
		// garde ses liens et sa roue. Le CSS ne peut pas faire du lien du nom celui qui couvre le rang.
		'base/network/ui/Person.u.php' => 2,
		'base/network/ui/Producer.u.php' => 1,
		// La liste des produits au téléphone (`ProductUi::getListRow()`). Le badge « Désactivé », qui redit l'état de
		// l'interrupteur, parti au téléphone : le CSS ne tire pas un mot d'un interrupteur. « Tout sélectionner » dans la barre
		// de la sélection : la case qui le fait au bureau est dans la tête du tableau, que le téléphone remplace par la sienne.
		'base/product/ui/Product.u.php' => 2,
		// Une le 2026-12-27 : au téléphone, le stock actuel du panneau est une tuile au-dessus du formulaire, à côté du vendu du
		// jour. Le CSS ne fait pas une tuile de la ligne du formulaire que le bureau garde.
		'base/product/ui/Stock.u.php' => 1,
		// « Modifier le stock » et l'état, dans le menu d'une variante (`VariantUi::getVariantMenu()`) : au bureau, le stock se
		// touche dans sa colonne et l'état a son interrupteur, et le CSS ne fait ni de l'un ni de l'autre une entrée de menu.
		'base/product/ui/Variant.u.php' => 2,
		// La date de création d'une structure de test (`RequestUi::getItemWithGear()`), redite sous le numéro au
		// téléphone : util-deck-aside-below-xs-down, seule variante qui passe l'aside sous la phrase, la refuse à une
		// tête qui porte aussi la roue d'un menu, qui passerait dessous avec elle. Et « Ouvrir », en tête du menu de la
		// carte au téléphone, où mène la flèche au bureau : le CSS ne fait pas d'un lien de la carte une entrée du menu. Et
		// le trait qui l'y sépare de « Supprimer », seul dans le menu du bureau.
		'base/sandbox/ui/Request.u.php' => 3,
		'base/scene/ui/Upload.u.php' => 1,
		// Le chevron d'une invitation en cours (`InviteUi::getManage()`), sans jumeau : au bureau, la roue porte les
		// gestes dans un menu, dont aucun lien n'ouvre le rang entier. Le CSS ne peut pas tirer de la roue le lien qui
		// couvre le rang.
		'base/structure/ui/Invite.u.php' => 1,
		// « Renommer » et « Inviter des membres » dans la roue d'un sous-groupe au téléphone (`SectionUi::getLine()`), que le
		// bureau montre par le nom et par le bouton du rang : le CSS ne fait ni de l'un ni de l'autre une entrée de sa roue.
		'base/structure/ui/Section.u.php' => 2,
		'base/structure/ui/Structure.u.php' => 1,
		// Le chevron d'un membre du groupe (`StructureCommunityUi::getMembersManage()`), sans jumeau : au bureau, la
		// roue porte les gestes dans un menu, dont aucun lien n'ouvre le rang entier. Le CSS ne peut pas tirer de la
		// roue le lien qui couvre le rang.
		'base/structure/ui/StructureCommunity.u.php' => 1,
		// « Modifier l'utilisateur », en tête de la roue d'un bannissement (`BanUi::getActions()`) et
		// d'un modèle examiné (`UserAvatarUploadUi::getExaminedRow()`) au téléphone, que le bureau montre par le nom : le CSS
		// ne fait pas d'un lien du rang une entrée de sa roue.
		'base/user/ui/Ban.u.php' => 1,
		'base/user/ui/UserAvatarUpload.u.php' => 1,
		// Une de plus le 2026-12-25 : le chevron d'un contrat de la liste (`ContractUi::getListRecord()`), sans jumeau : au
		// bureau, le nom et « Voir le contrat » ouvrent la même page. Son lien couvre le rang, le CSS ne sait pas le poser.
		'commercialisation/amap/ui/Contract.u.php' => 3,
		// Le chevron d'une ligne d'adhérent, sans jumeau : au bureau, le nom ouvre la même fiche, et la ligne porte une
		// case qu'un lien ne peut pas envelopper. Son lien couvre le rang (`util-table-row-open`), le CSS ne sait pas le poser.
		// Et le libellé « Tout sélectionner » de la case de tête, sans jumeau : au bureau, la case se lit en tête de la
		// colonne des cases ; au téléphone, la tête ne garde qu'elle, et le CSS ne sait pas écrire son texte.
		// Une de plus le 2026-11-25 : le saut qui coupe en deux lignes le libellé d'un geste de la barre de sélection
		// (`CustomerUi::getBatchLabel()`), sans jumeau : le libellé reste un seul texte, et le CSS ne sait pas faire
		// passer à la ligne entre deux mots choisis sans balise.
		// Une de plus le 2026-12-25 : le chevron d'un contrat de la fiche (`CustomerUi::getSubscriptions()`), sans jumeau,
		// pour la même raison que celui d'un adhérent de la liste.
		'commercialisation/amap/ui/Customer.u.php' => 4,
		// Le libellé « Tout sélectionner » de la case de tête des clients à ajouter (`CustomerLinkUi::getList()`), sans
		// jumeau, pour la même raison que celui de la liste des adhérents.
		'commercialisation/amap/ui/CustomerLink.u.php' => 1,
		'commercialisation/amap/ui/Distribution.u.php' => 1,
		// « À régler », le mot court du badge d'une cotisation due dans « Son adhésion » (`MembershipUi::getBadge()`) :
		// d'un seul tenant, « Cotisation à régler » faisait défiler la fiche à 360, et le CSS ne sait pas écrire un
		// texte que le balisage ne porte pas.
		'commercialisation/amap/ui/Membership.u.php' => 1,
		// Le libellé « Tout sélectionner » de la case de tête des demandes en attente, sans jumeau, pour la même raison
		// que celui de la liste des adhérents.
		'commercialisation/amap/ui/MembershipRequest.u.php' => 1,
		// Le chevron d'une ligne de producteur, sans jumeau, pour la même raison que celui d'une ligne d'adhérent.
		'commercialisation/amap/ui/Producer.u.php' => 1,
		// Le libellé « Tout sélectionner » de la case de tête d'« À encaisser », sans jumeau, pour la même raison que
		// celui de la liste des adhérents. Et la page que le nom d'un rang ouvre au bureau, en tête du menu que le rang
		// ouvre au téléphone (`SubscriptionPaymentUi::getNameItem()`) : le CSS ne déplace pas un nom dans un menu.
		'commercialisation/amap/ui/SubscriptionPayment.u.php' => 2,
		// Ce que couvre une cagnotte, en phrase au téléphone (`WalletUi::getCovered()`) : au bureau, la tête « Couvre »
		// nomme la valeur, et le CSS ne sait pas écrire son texte, « Toute la saison réglée » pour « toute la saison ».
		'commercialisation/amap/ui/Wallet.u.php' => 2,
		// Deux de plus le 2026-12-27, pour les offres d'un catalogue au téléphone. « Tout sélectionner » dans la barre de la
		// sélection (`OfferUi::getBatch()`) : les cases qui le font au bureau sont dans la tête de chaque catégorie, que le téléphone
		// ne montre pas. « Supprimer du catalogue » au pied du panneau d'une offre : le rang du téléphone n'a pas la corbeille du
		// bureau, et le CSS ne porte pas un bouton d'un rang dans un panneau.
		'commercialisation/catalog/ui/Offer.u.php' => 6,
		'commercialisation/external/ui/Document.u.php' => 2,
		// Les taxes des prix d'une commande, dans le titre « Vente » (`LineUi::getSaleOrder()`) : au bureau, les têtes de
		// colonne les disent, et le CSS ne sort pas un mot d'une tête de tableau.
		'commercialisation/external/ui/Line.u.php' => 1,
		// L'icône de carte d'un lieu de vente (`ListingUi::getPlaces()`), sans jumelle : au téléphone, elle dit ce que le rang
		// ouvre à la place du mot « Itinéraire », que le bureau garde. Et la virgule de l'adresse (même méthode), à la place du
		// retour à la ligne du bureau : le CSS n'écrit pas de texte sans une règle propre à cet écran.
		'commercialisation/local/ui/Listing.u.php' => 2,
		// « Voir la structure », en tête de la roue d'une fiche examinée au téléphone (`ListingAdminUi::getExaminedActions()`), que
		// le bureau montre par le nom : le CSS ne fait pas d'un lien du rang une entrée de sa roue.
		'commercialisation/local/ui/ListingAdmin.u.php' => 1,
		'commercialisation/local/ui/Nav.u.php' => 2,
		// L'image de la première famille, sans jumelle, devant le nom d'un producteur sans photo (`SearchUi::getPhotos()`) :
		// le rang du téléphone aligne ses noms derrière une image, la carte du bureau commence par le nom, et le CSS ne
		// tire pas une image d'un texte.
		'commercialisation/local/ui/Search.u.php' => 1,
		// La date et l'auteur d'un rang de l'historique des règlements d'un adhérent d'AMAP (`WalletUi::getHistoryRow()`
		// resserré), redits sous l'opération, leurs colonnes étant cachées au téléphone. Le CSS ne fait pas passer une
		// cellule d'une colonne de tableau sous le contenu d'une autre.
		// Puis « Montant de la recharge » (`WalletUi::refill()`), le libellé du champ au téléphone, où le titre du bureau
		// redirait celui du panneau : le CSS ne tire pas ce libellé du titre.
		'commercialisation/payment/ui/Wallet.u.php' => 2,
		// Le chevron d'une ligne de collecte de prix, sans jumeau, pour la même raison que celui d'une ligne d'adhérent.
		// Le titre de filière du tableau des prix, sans jumeau : le bureau garde sa disposition (décidé le 2026-11-10), et
		// au téléphone le nom de la filière, qui change à chaque groupe et occupe un rang à lui, ne se tire d'aucun
		// attribut d'un rang de prix. Le tiret d'une fourchette sans bornes distinctes, sans jumeau : le socle retire une
		// cellule vide du rang empilé, et le CSS ne peut écrire le tiret qu'en la gardant. « Terminer la collecte » dans la
		// roue d'une collecte au téléphone, que le bureau montre en bouton : le CSS ne fait pas d'un bouton de la barre une
		// entrée de sa roue.
		'commercialisation/quotation/ui/Collect.u.php' => 4,
		// Le libellé « Tout sélectionner » de la case de tête des fermes d'une collecte, sans jumeau, comme celui des
		// adhérents d'une AMAP : au téléphone, la tête ne garde que la case, et le CSS ne sait pas écrire son texte.
		'commercialisation/quotation/ui/Community.u.php' => 1,
		// Le chevron d'une ligne du relevé public, sans jumeau, pour la même raison que celui d'une ligne d'adhérent.
		'commercialisation/quotation/ui/Public.u.php' => 1,
		// Les deux graphiques de la fiche d'une cotation (`ResultUi::getChart()`), dessinés une fois par écran : le texte d'un SVG
		// rétrécit avec sa largeur, et le CSS ne change ni son cadre ni le nombre de ses graduations.
		'commercialisation/quotation/ui/Result.u.php' => 1,
		// La recherche de la saisie des prix (`SuggestionUi::getSearch()`), sans jumelle : le bureau n'en a pas, il lit la liste
		// en colonnes, et le CSS ne filtre pas des rangs.
		'commercialisation/quotation/ui/Suggestion.u.php' => 1,
		// Entrée du 2026-12-05 : la grille des produits d'un panier sur l'année compte 52 semaines au bureau et 12 mois
		// au téléphone, deux tables sans les mêmes colonnes, que le CSS ne passe pas de l'une à l'autre. Le nombre de
		// compositions d'un panier, dans la synthèse de tous les paniers, dit au téléphone ce qu'il compte, que le bureau
		// lit dans l'en-tête : la cellule du geste d'une carte n'a pas de libellé.
		'commercialisation/selling/ui/CompositionSeason.u.php' => 2,
		// Entrée du 2026-12-26, dans la fiche d'une espèce ou d'un produit : le volume et le prix de l'année et de celle d'avant
		// (`AnalyzeUi::getVolumesTable()`), que le bureau lit sur la ligne « Total » de la synthèse mensuelle : le CSS ne fait
		// pas d'une ligne d'un tableau une liste.
		'commercialisation/selling/ui/Analyze.u.php' => 1,
		// Le numéro d'un client, dans sa colonne au bureau et devant les marques de la seconde ligne au téléphone, comme
		// celui d'une facture : une cellule de table ne passe pas dans une autre.
		'commercialisation/selling/ui/Customer.u.php' => 2,
		// L'échéance d'une facture de la liste et celle que partage un groupe de date, dans l'état sous 1600 px et dans la
		// colonne Échéance au-dessus ; les gestes d'un brouillon à côté du client, au bureau, et au pied de la carte au
		// téléphone ; l'envoi dans sa colonne au bureau, et au bout de la ligne du numéro sur la carte : une cellule de
		// table ne passe pas dans une autre. L'envoi de la colonne, en icônes de 768 à 991 px et en toutes lettres
		// au-dessus : deux libellés que le CSS ne sait pas écrire.
		'commercialisation/selling/ui/Invoice.u.php' => 7,
		// Entrée du 2026-12-05 : le nom d'un produit du panier finit à la colonne des quantités au bureau et prend toute la
		// rangée au téléphone, deux largeurs de colspan que le CSS ne sait pas écrire.
		'commercialisation/selling/ui/Item.u.php' => 3,
		// Deux libellés raccourcis que le CSS ne sait pas écrire : « Paiement » pour « Mode de règlement », et
		// l'icône de la corbeille pour « Supprimer la vente ».
		'commercialisation/selling/ui/Market.u.php' => 2,
		// Les mentions qu'un téléphone lit sous le vendeur ou sous la vente, faute de place pour leurs colonnes : les heures
		// d'un poste ouvert, le constat d'une carte à vérifier, le vendeur et le paiement d'une vente restée sur un poste
		// (getCloseDrafts()), le motif d'une vente mise de côté déjà enregistrée à la clôture ou sans réponse de SumUp.
		'commercialisation/selling/ui/MarketDevice.u.php' => 6,
		'commercialisation/selling/ui/Merchant.u.php' => 2,
		'commercialisation/selling/ui/Order.u.php' => 1,
		// Une le 2026-12-27 : au téléphone, le tri par date se prend dans la roue de la page tant que la tête de la liste ne porte
		// pas cette colonne. Le CSS ne fait pas d'une tête de colonne une entrée de la roue.
		'commercialisation/selling/ui/Stock.u.php' => 1,
		'commercialisation/selling/view/Market.php' => 2,
		// Une de plus le 2026-12-14 : la ligne d'un contrat dû (`getSummaryDue()`) reprend le colis sous le prix unitaire de 576 à 767 px,
		// là où la colonne Colis est masquée et le prix affiché, comme le fait `getProducts()` : le CSS ne passe pas un contenu d'une
		// cellule d'un tableau à une autre.
		'commercialisation/shop/ui/Basket.u.php' => 5,
		'commercialisation/shop/ui/Date.u.php' => 1,
		'commercialisation/shop/view/Shop.php' => 2,
		// Le sommaire des règles de contribution (`BuildUi::getRules()`), replié en tête du texte sous 992 px, double la colonne
		// de côté du bureau : le CSS ne la remonte pas au-dessus du texte et ne la replie pas.
		'community/build/ui/Build.u.php' => 1,
		// La rangée des pages de la documentation au-dessus du titre, sous 992 px, double la colonne de côté : la colonne est dans
		// le corps de l'écran, sous la tête que pose le gabarit, et le CSS ne la remonte pas au-dessus du titre. La bulle du robot,
		// au téléphone seul, ouvre en menu les liens que le bureau montre en ligne sous le titre : le CSS ne fait pas d'une ligne
		// de liens le menu qu'un bouton ouvre (décidé le 2026-12-23).
		'community/build/ui/Documentation.u.php' => 2,
		// Les puces des calques de la carte au téléphone (MapUi::getChips()) redisent le menu latéral, posé par le gabarit hors de la page.
		'community/exploration/ui/Map.u.php' => 1,
		// Le sommaire des règles de la communauté (`GuidelinesUi::getPage()`), replié en tête du texte sous 992 px, double la
		// colonne de côté du bureau : le CSS ne la remonte pas au-dessus du texte et ne la replie pas.
		'community/forum/ui/Guidelines.u.php' => 1,
		// L'entrée de la photo d'un instantané (`ShowcaseUi::getPhotoField()`) : des cases au doigt, prendre ou choisir, au
		// téléphone, la zone où l'on glisse au bureau, comme le dépôt d'un justificatif. Une case ne devient pas une zone de
		// dépôt par le CSS sans redéfinir un composant.
		'community/forum/ui/Showcase.u.php' => 1,
		// « Voir le projet », en tête du menu de la roue d'un projet au téléphone (`ProjectUi::getManageDecks()`), où mène le nom
		// de la carte au bureau : le CSS ne fait pas d'un lien de la carte une entrée du menu de sa roue.
		'community/project/ui/Project.u.php' => 1,
		// Doublon à résorber, apporté par l'API : la conséquence d'un droit, rendue une seconde fois sous son nom
		// quand sa colonne part.
		'framework/api/ui/Oauth.u.php' => 1,
		// Entrée du 2026-12-26 : les produits d'un rapport (`ReportUi::getProducts()`), des cartes côte à côte au bureau et une
		// liste au téléphone, une ligne par unité sous le nom : le CSS ne fait pas d'une carte les rangs d'une liste.
		'main/analyze/ui/Report.u.php' => 1,
		// Un texte de la page qui nomme une classe hide-*-up sans rendre d'élément : la présentation de
		// util-basket-bar. S'y ajoute la cellule du chevron de la démo de util-table-stack sur un
		// tableau HTML, le geste du téléphone sans jumeau des écrans de l'Équipe (base/hr/ui ci-dessus), que le CSS
		// ne sait pas tirer du nom.
		// Dont le chevron de la démonstration de util-table-stack-compact, sans jumeau comme sur les écrans qu'elle présente : son lien couvre le rang, et au bureau il couvrirait la case.
		// Dont le chevron et le badge « Désactivé » de la démonstration de util-list-swipe, comme sur la liste des
		// produits qu'elle présente.
		// Dont le libellé « Tout sélectionner » de la tête de la démonstration de util-table-stack-compact, comme sur la liste
		// des adhérents qu'elle présente : au téléphone, la tête ne garde que sa case, et le CSS ne sait pas écrire son texte.
		// Dont le chevron de la démonstration de util-table-stack-action-below, comme sur la liste des justificatifs
		// qu'elle présente : son lien couvre le rang, et au bureau il couvrirait la case.
		// Dont la seconde bande de la démonstration de util-table-group-rule-md-down, comme dans le prévisionnel : le
		// colspan d'un th ne se change pas en CSS.
		// Dont la roue d'une ligne de la démonstration de util-deck-rows-sm-down, comme dans le menu du site (`ManageUi`
		// ci-dessous) : le CSS ne range pas dans un menu les boutons que le bureau montre.
		'main/design/ui/Design.u.php' => 9,
		// « Voir la formation », en tête de la roue d'un rang du catalogue public au téléphone (`CatalogUi::getRowGestures()`), que
		// le bureau montre par le nom et par l'œil : le CSS ne fait pas d'un bouton du rang une entrée de sa roue.
		'main/learning/ui/Catalog.u.php' => 1,
		// La console des formations d'un réseau au téléphone (`CourseUi::getNetworkTable()`, `getStateFigures()`). Le
		// chevron d'une formation, sans jumeau : au bureau, la roue et le nom mènent à l'édition, et le CSS ne tire pas
		// d'un lien de cellule celui qui couvre le rang. Les chiffres qui filtrent la liste, sans jumeau : au bureau, les
		// colonnes donnent chaque compte, et le CSS ne fait pas d'une colonne un total qui filtre.
		'main/learning/ui/Course.u.php' => 3,
		// Le chevron d'un inscrit (`DateEnrollmentUi::getRow()`), sans jumeau : au bureau, le nom mène à la même
		// fiche, et le CSS ne tire pas d'un lien de cellule celui qui couvre le rang.
		'main/learning/ui/DateEnrollment.u.php' => 1,
		// Le chevron d'une des dernières inscriptions (`DateEnrollmentLastUi::getRow()`), sans jumeau : au bureau, le nom de
		// la formation mène à la même page, et le CSS ne tire pas d'un lien de cellule celui qui couvre le rang.
		'main/learning/ui/DateEnrollmentLast.u.php' => 1,
		// Le chevron d'un diagnostic de l'onglet du réseau (`DiagnosticUi::getCommunityRow()`), sans jumeau : au bureau,
		// le nom mène à la même fiche, et le CSS ne tire pas d'un lien de cellule celui qui couvre le rang.
		'main/learning/ui/Diagnostic.u.php' => 1,
		// Les dates d'un réseau au téléphone, où les colonnes partent. La date sous le nom, jumelle de sa colonne, chez un
		// encadrant (`DateUpcomingUi::getRunList()`) et chez un membre (`DateUpcomingUi::getMemberList()`), et la date et les
		// présents sous le nom des dates qui attendent leurs certificats VIVEA (`DateUpcomingUi::getClosingRow()`) : la grille
		// ne fait pas passer une cellule sous sa voisine. Le nombre de dates du mois quand un état est choisi
		// (`DateUpcomingUi::getMonth()`), sans jumeau : l'état ne réduit que la liste du téléphone, et le CSS ne compte pas.
		'main/learning/ui/DateUpcoming.u.php' => 4,
		// Le sommaire d'un article d'aide (`HelpArticleUi::getArticle()`), replié en tête du texte sous 992 px, double la colonne
		// de côté du bureau : le CSS ne la met pas dans le texte et ne la replie pas. Et « Lire tout l'article » au sommaire du
		// téléphone (`HelpArticleUi::getChapterWhole()`), que le bureau montre par le nom du module : le nom y déplie le module, et
		// le CSS n'en tire pas une ligne à part.
		'main/learning/ui/HelpArticle.u.php' => 2,
		// Le chevron d'un stagiaire du suivi (`ProgressUi::getTrackRow()`), sans jumeau : au bureau, le nom mène au même
		// journal, et le CSS ne tire pas d'un lien de cellule celui qui couvre le rang.
		'main/learning/ui/Progress.u.php' => 1,
		// Les leçons restantes du journal (`ReadingUi::getSummary()`), que la grille du suivi montre au bureau et que
		// le rang du téléphone tait : le CSS ne fait pas d'une ligne de N colonnes une rangée de fiche.
		'main/learning/ui/Reading.u.php' => 1,
		// Le numéro d'un module dans la tête de sa carte (`TutorialUi::getChapter()`), que le bureau montre par la pastille de
		// l'étape aux tutoriels et ne montre pas à l'aide : le CSS ne tire pas un numéro d'une pastille qui n'est pas toujours là.
		'main/learning/ui/Tutorial.u.php' => 1,
		// La bande de la copie d'hier, sur le modèle de celle du bac à sable : une phrase au bureau, « Copie d'hier » ou le
		// nom du compte consulté au téléphone. Le CSS ne remplace pas un texte par un autre, et la phrase pousserait le
		// bouton hors de l'écran.
		'internal/yesterday/ui/YesterdayLogin.u.php' => 2,
		// La légende d'un graphique au téléphone, sous lui (`StatisticUi::getChartLegend()`) : au bureau, elle est dessinée dans
		// le canvas, d'où le CSS ne la sort pas, et au téléphone ses séries y prendraient la hauteur du graphique.
		'main/admin/ui/Statistic.u.php' => 1,
		// « Fonctionnalités » devient une icône au téléphone : le CSS ne sait pas remplacer un mot par une icône, et le mot
		// prendrait la place des deux liens qui le suivent.
		'main/main/view/Base.php' => 1,
		// La bande du bac à sable dit « Bac à sable » au téléphone et une phrase au bureau : le CSS ne remplace pas un
		// texte par un autre, et la phrase pousserait le bouton hors de l'écran.
		'main/main/view/Root.php' => 1,
		'main/presentation/ui/Landing.u.php' => 1,
		// Le chevron ou le crayon d'un rang de page ou d'actualité (`ManageUi::getOpen()`), sans jumeau : au bureau, le
		// titre d'une page mène à la page publique et la roue porte les gestes dans un menu, dont aucun lien n'ouvre le
		// rang entier. S'y ajoute « Sans contenu », l'état que le téléphone lit à la place du verbe « Rédiger », que le
		// rang couvre : le CSS ne tire pas un état d'un verbe. Puis le menu d'une ligne du menu du site, qui réunit les deux
		// boutons du bureau et les gestes que le bureau fait par la poignée : le CSS ne range pas un bouton dans un menu.
		'main/website/ui/Manage.u.php' => 3,
		// Les gestes de la roue du bureau (statut, suppression) dans le formulaire d'une actualité, que le rang ouvre
		// au téléphone, où la roue part : au bureau, la roue les garde, un geste n'a qu'une place.
		'main/website/ui/News.u.php' => 2,
		// Les gestes de la roue du bureau (statut, rédaction, suppression) dans le panneau d'une page, que le rang
		// ouvre au téléphone, où la roue part : au bureau, la roue et la colonne Contenu les gardent.
		'main/website/ui/Webpage.u.php' => 2,
		// Un élément propre au téléphone : le chevron dont le lien couvre le rang (`util-table-row-open`).
		'production/aid/ui/Aid.u.php' => 1,
		// « Modifier l'utilisateur », en tête de la roue d'un modèle examiné au téléphone (`DecorUploadUi::getExaminedRow()`), que
		// le bureau montre par le nom de l'auteur : le CSS ne fait pas d'un lien du rang une entrée de sa roue.
		'production/map/ui/DecorUpload.u.php' => 1,
		'production/map/ui/Plan.u.php' => 1,
		// Une de plus le 2026-12-08 : le jour abrégé du bouton des ventes sous 992 (« mar. 22 »), que le CSS ne tire pas
		// du jour entier, l'abréviation portant un point. « Stock », que la case du stock porte sous le nom de l'espèce, ne
		// compte plus : il s'y montre aussi au bureau dans un tableau étroit, et c'est la feuille qui le retire.
		'production/planning/ui/HarvestWeek.u.php' => 3,
		'production/planning/ui/Tab.u.php' => 1,
		'production/planning/ui/TaskDay.u.php' => 1,
		'production/planning/ui/TaskDetail.u.php' => 1,
		'production/planning/ui/TaskWeek.u.php' => 1,
		'production/planning/ui/TaskYear.u.php' => 1,
		// Entrée du 2026-12-26 : les surfaces d'une saison (`AnalyzeUi::getAreaByGreenhouse()`), trois tuiles au bureau et une fiche au
		// téléphone, où trois tuiles empilées prennent un écran entier : le CSS ne range pas une tuile dans la rangée d'une fiche.
		'crop/plant/ui/Analyze.u.php' => 1,
		// La bande « Plan de culture » de la tête du prévisionnel, une colonne de moins de 768 à 991 px où la Surface est masquée :
		// le colspan d'un th ne se change pas en CSS (décidé le 2026-12-01).
		'crop/plant/ui/Forecast.u.php' => 1,
		// « Voir l'espèce », en tête du menu d'une espèce au téléphone, que le bureau montre par son nom : le CSS ne fait pas du
		// nom du rang une entrée de sa roue.
		'crop/plant/ui/Plant.u.php' => 1,
		// « Supprimer » dans la modification d'un calibre et d'une variété, au téléphone, où le rang n'ouvre que ce panneau :
		// le CSS ne fait pas passer la corbeille du rang dans le panneau.
		'crop/plant/ui/Size.u.php' => 1,
		'crop/plant/ui/Variety.u.php' => 1,
		// Entrée du 2026-12-26 : le libellé « Année » d'une intervention (`FlowUi::getWeekField()`), sans jumeau : au bureau, l'année
		// suit la semaine sur sa ligne, sous le libellé de la semaine, et le CSS ne tire pas un libellé d'un autre.
		'crop/sequence/ui/Flow.u.php' => 1,
		'crop/sequence/ui/Sequence.u.php' => 2,
		// Entrée du 2026-12-26 : la productivité, une grille d'une colonne par intervention au bureau et une seule
		// intervention au téléphone, choisie au-dessus de la liste (`getPaceList()`), avec l'année d'avant sous l'année.
		'crop/series/ui/Analyze.u.php' => 1,
		// Le crayon d'une variété de Semences et plants (`CultivationUi::getSeedlingRow()`), sans jumeau, comme celui d'une
		// absence : au téléphone son lien couvre le rang et ouvre la modification de la variété ; le CSS ne tire pas de la
		// roue du bureau le lien qui couvre le rang.
		'crop/series/ui/Cultivation.u.php' => 1,
		'crop/series/ui/Header.u.php' => 1,
		// Les totaux d'un groupe de la Pépinière : leurs colonnes au bureau, sous le titre au téléphone, une autre cellule
		// où la grille ne peut pas les déplacer.
		'crop/series/ui/Nursery.u.php' => 1,
		// La bande d'une semaine des Paniers de l'année, sa liste d'espèces à cocher et la roue qui reprend les portes de la
		// carte. Le CSS ne fait ni une liste d'une colonne de la grille, ni un menu de boutons.
		'production/toolbox/ui/Composition.u.php' => 1,
		// « Fait », en tête de la roue d'un entretien au téléphone, que le bureau montre par le bouton du rang : le CSS ne fait
		// pas d'un bouton du rang une entrée de sa roue.
		'production/toolbox/ui/Maintenance.u.php' => 1,
		// Le tableau des compteurs d'eau sur la carte de l'accueil des outils (`ToolUi::getDetail()`), sans jumeau : au bureau, la
		// carte ne dit que le total de l'année et le dernier relevé, tous compteurs réunis (décidé le 2026-12-25).
		'production/toolbox/ui/Tool.u.php' => 1,
		// « Voir la série » et « Voir le produit », en tête de la roue d'un traitement au téléphone
		// (`TreatmentUi::getActions()`), que le bureau montre par le nom de la série et celui du produit : le CSS ne fait pas
		// d'un lien du rang une entrée de sa roue.
		'production/toolbox/ui/Treatment.u.php' => 2,
		// « Voir la fiche », en tête de la roue d'un produit phytosanitaire au téléphone (`ToolUi::getDropdown()`), que le bureau
		// montre par le nom du produit : le CSS ne fait pas d'un lien du rang une entrée de sa roue.
		'production/work/ui/Tool.u.php' => 1,
		// « Tout sélectionner » dans la barre des participants d'un essai, au téléphone, où la carte cache la case du rang
		// et la liste sa tête : le CSS ne sort pas de la liste la case de sa tête.
		'production/trial/ui/Participant.u.php' => 1,
		// Le favori, les interventions et chaque méthode, dans la roue d'une intervention au téléphone, que le bureau montre par
		// l'étoile, le compte et le bouton de chaque méthode : le CSS n'en fait pas des entrées de la roue. Et le lien vers les
		// catégories, sans l'encart que le téléphone ne montre pas : aucune variante du socle ne retire le cadre et l'icône d'un
		// util-block-info.
		'production/work/ui/Action.u.php' => 2,
	];

	public function init() {

		foreach(\dev\SentinelLib::getFiles('.php') as $file => $path) {

			if(str_ends_with($file, '.t.php')) {
				continue;
			}

			$this->addFound(self::RULE, $file, self::findNarrowOnly(explode("\n", file_get_contents($path))));

		}

	}

	/**
	 * Une ligne est relevée une fois, quel que soit le nombre de classes qu'elle porte : la déclaration compte
	 * les lignes de `git grep`. Une ligne de commentaire ne pose aucune classe ; un `hide-*-down` est un retrait,
	 * pas un second rendu.
	 *
	 * @param string[] $lines
	 * @return int[]
	 */
	private static function findNarrowOnly(array $lines): array {

		$found = [];

		foreach($lines as $position => $line) {

			if(preg_match('/^\s*(\/\/|\*|\/\*)/', $line) === 1) {
				continue;
			}

			if(preg_match('/(?<![\w-])hide-(xxs|xs|sm|md|lg|xl|xxl|lateral)-up(?![\w-])/', $line) === 1) {
				$found[] = $position + 1;
			}

		}

		return $found;

	}

	public function testDetectors(): void {

		$lines = explode("\n", <<<'PHP'
			$h .= '<span class="hide-md-up">'.$date.'</span>';
			$h .= '<td class="hide-sm-down">'.$date.'</td>';
			$h .= '<div class="util-basket-bar hide-lg-up hide-xs-up">';
			// Au téléphone, la date passe sous le nom (`hide-md-up`).
			 * `hide-sm-up` garde l'icône seule.
			$h .= '<div class="my-hide-md-up">';
			$h .= '<div class="hide-md-upper">';
			$h .= \main\DesignUi::getStack($rows, 'hide-lateral-up');
			$h .= '<div class="hide-'.$size.'-up">';
			PHP);

		$this->assertEquals([1, 3, 8], self::findNarrowOnly($lines));

	}

	public function testDuplicateMarkup(): void {
		$this->assertRatchet(self::RULE, self::DECLARED, 'un élément que seuls les écrans étroits montrent (hide-*-up) est en général le second rendu d\'un élément du bureau : déplacer le premier par la grille d\'un nœud unique, ou déclarer l\'exception par un commentaire sur sa ligne qui dit pourquoi le CSS ne le peut pas, puis monter le compte de son fichier, la même raison en commentaire de l\'entrée');
	}

}
?>
