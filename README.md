# OFPPT OLMS — Tableau de Bord Multi-Niveaux (`local_ofpptdashboard`)

Plugin local Moodle **4.1.22 / PHP 8.1.2** développé pour l'**OFPPT** (Office de la Formation Professionnelle et de la Promotion du Travail) — suivi multi-niveaux des 12 Directions Régionales, Complexes/CMC/EFP, Secteurs, Filières, Modules, Groupes, Formateurs et Stagiaires avec synchronisation **eNote**, exports **Excel (.xlsx)** et **PDF (.pdf)**, et gestion des réclamations.

## Structure du dépôt
- `local/ofpptdashboard/` : Plugin Moodle complet prêt à déployer dans `<moodle_root>/local/ofpptdashboard/` (voir `local/ofpptdashboard/DEPLOYMENT_OLMS.md`).
- `sandbox/` : Environnement de démonstration autonome avec base SQLite schéma Moodle (`mdl_*` + `mdl_local_ofppt_*`).
- `api/index.py` & `vercel.json` : Adaptateur serverless Vercel pour héberger la démonstration interactive en ligne.

## Comptes de démonstration (Mot de passe : `Ofppt@2026`)
- **Admin Central (Mgmt 3)** : `admin.central`
- **Directeur Régional (Mgmt 2)** : `dr.casablanca`, `dr.rabat`
- **Directeur EFP (Mgmt 1)** : `dir.sidimaarouf`, `dir.tetouan`
- **Formateurs** : `form.karim.bennani`, `form.amine.chakiri`, `form.mehdi.haddad`, `form.31.berrada`
- **Stagiaires** : `stag.001`, `stag.036`, `stag.146`, `stag.106`, `stag.064`
