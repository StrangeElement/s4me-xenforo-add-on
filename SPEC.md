# SPEC.md — Add-on XenForo `S4ME/SearchFixes`

## 1. Contexte et objectifs
Ce projet vise à créer un add-on léger et propre pour **XenForo 2.3+** (environnement **PHP 8.3**, moteur de recherche natif **MySQL/MariaDB Full-Text Search**) pour le forum `s4me.info`.

L'add-on doit résoudre deux problèmes précis sans jamais modifier les fichiers cœur de XenForo (uniquement via *Class Extensions*, *Template Modifications* et options natives) :

1. **Corriger le bogue des *stop words* avec majuscule :** lorsqu'une requête de recherche contient un *stop word* comportant au moins une majuscule (ex. `The`, `And`, `For`, `With`), la recherche ne retourne aucun résultat.
2. **Changer l'ordre de tri par défaut des résultats :** utiliser **Plus récent (`date`)** par défaut au lieu de **Pertinence (`relevance`)**, tout en laissant aux utilisateurs la possibilité de choisir manuellement *Pertinence* dans la recherche avancée.

---

## 2. Spécifications fonctionnelles

### Fonctionnalité A : Correction des *stop words* sensibles à la casse
- **Symptôme actuel :** Dans `XF\Search\Source\MySqlFt`, la liste des *stop words* est en minuscules. Si un utilisateur tape un *stop word* avec une majuscule (ex. `"The study"` ou `"With fatigue"`), le filtre de *stop words* de XenForo ne le reconnaît pas comme tel et l'inclut comme mot obligatoire (`+The`) dans la requête `MATCH ... AGAINST (... IN BOOLEAN MODE)`. MySQL Full-Text ignore ensuite ce *stop word* dans l'index, ce qui fait échouer la condition obligatoire et renvoie **0 résultat**.
- **Comportement attendu :**
  - Les *stop words* doivent être détectés et filtrés **sans tenir compte de la casse** (comparaison normalisée en minuscules via `utf8_strtolower` / `mb_strtolower`).
  - La casse des autres termes ou la structure des expressions entre guillemets (`"exact phrase"`) et des opérateurs booléens ne doit pas être cassée.
  - Si tous les mots saisis sont des *stop words* ou trop courts, XenForo doit conserver son comportement normal (message d'erreur standard plutôt qu'un crash).

### Fonctionnalité B : Tri par défaut sur « Plus récent » (`date`)
- **Comportement actuel :** Lors d'une recherche rapide (barre de recherche en haut du forum) ou d'une recherche sans ordre explicitement spécifié, XenForo trie par `relevance` dès que des mots-clés sont présents.
- **Comportement attendu :**
  - Toute recherche lancée depuis la **barre de recherche rapide** (Quick Search) doit trier par **`date`** (plus récent en premier) par défaut.
  - Sur la page de **recherche avancée**, l'option sélectionnée par défaut dans le sélecteur d'ordre doit être **`date`**.
  - Si un utilisateur sélectionne explicitement **`relevance`** dans la recherche avancée (ou via un paramètre URL explicite `order=relevance`), son choix doit être respecté.

---

## 3. Architecture technique cible (XenForo 2.3)

- **Add-on ID :** `S4ME/SearchFixes`
- **Espace de noms PHP :** `S4ME\SearchFixes`
- **Prérequis :** XenForo `>= 2.3.0`, PHP `>= 8.3`

### Points d'extension pressentis (à vérifier dans le code source XF 2.3)
1. **`XF\Search\Source\MySqlFt`** (Class Extension → `S4ME\SearchFixes\XF\Search\Source\MySqlFt`)
   - Inspecter `splitKeywords()` / `parseKeywords()` / `getStopWords()` dans la version exacte de XenForo 2.3 installée.
   - Appliquer une normalisation en minuscules lors de la vérification contre les *stop words* avant la construction de la requête MySQL Boolean Mode.
2. **`XF\Pub\Controller\Search`** (Class Extension → `S4ME\SearchFixes\XF\Pub\Controller\Search`)
   - Inspecter `prepareSearchQuery()` et `actionSearch()` pour définir `date` comme valeur par défaut lorsque aucun ordre explicite n'est fourni par l'utilisateur.
3. **Templates (Template Modifications)**
   - Vérifier si la barre de recherche rapide (`PAGE_CONTAINER` ou macro de recherche) et le formulaire de recherche avancée (`search_form_macros`) présélectionnent `relevance`, et ajuster proprement vers `date` si nécessaire.
4. **Options Admin CP (optionnel mais recommandé)**
   - Ajouter deux cases à cocher dans un groupe d'options dédié (ou sous *Search options*) pour pouvoir activer/désactiver indépendamment :
     - `s4meSearchFixUppercaseStopWords` (défaut : activé)
     - `s4meSearchDefaultOrderDate` (défaut : activé)

---

## 4. Critères d'acceptation et tests manuels

1. **Test *stop words* avec majuscule :**
   - Rechercher `The fatigue` → retourne des résultats (ne renvoie plus 0 résultat).
   - Rechercher `AND study` → retourne des résultats.
   - Rechercher `the fatigue` (tout en minuscules) → retourne les mêmes résultats que `The fatigue`.
2. **Test tri par défaut :**
   - Lancer une recherche depuis la barre de recherche rapide en haut du forum → les résultats s'affichent du plus récent au plus ancien (`date`).
   - Ouvrir la recherche avancée → le champ *Order by* est positionné sur *Date* par défaut.
   - Choisir manuellement *Relevance* dans la recherche avancée et lancer la recherche → les résultats sont bien triés par pertinence.
3. **Qualité et compatibilité :**
   - Aucune erreur ni avertissement de dépréciation PHP 8.3 dans le *Server error log* de XenForo.
   - L'add-on s'installe, se désactive et se désinstalle proprement depuis l'Admin CP sans laisser de traces.

---

## 5. Hors périmètre
- Support d'Elasticsearch / XenForo Enhanced Search (le forum utilise MySQL Full-Text Search).
- Modification de la liste des *stop words* côté serveur MySQL (`ft_stopword_file` / `innodb_ft_server_stopword_table`).