# Guide de Déploiement — `local_ofpptdashboard` sur OLMS (`olms.ofppt.ma`)

Environnement cible vérifié :
- **OS** : Ubuntu 22.04.5 LTS
- **Moodle** : 4.1.22 (LTS)
- **PHP** : 8.1.2 (`php8.1-fpm` & `php8.1-cli`)
- **Web** : Nginx 1.18.0 (HTTPS + `X-Content-Type-Options: nosniff` + HSTS)

---

## 1. Pré-requis & Sauvegarde
```bash
# Activer le mode maintenance Moodle
sudo -u www-data /usr/bin/php8.1 /var/www/moodle/admin/cli/maintenance.php --enable

# Sauvegarder la base de données avant installation
mysqldump -u <dbuser> -p <moodle_db> > /backup/olms_pre_ofpptdashboard_$(date +%Y%m%d).sql
```

## 2. Copie du plugin & Permissions
```bash
# Copier le dossier local/ofpptdashboard dans le répertoire Moodle
sudo cp -r local/ofpptdashboard /var/www/moodle/local/ofpptdashboard
sudo chown -R www-data:www-data /var/www/moodle/local/ofpptdashboard
sudo find /var/www/moodle/local/ofpptdashboard -type d -exec chmod 755 {} \;
sudo find /var/www/moodle/local/ofpptdashboard -type f -exec chmod 644 {} \;
```

## 3. Validation syntaxique PHP 8.1 & Mise à niveau XMLDB
```bash
# Vérification syntaxique de tous les fichiers PHP
find /var/www/moodle/local/ofpptdashboard -name "*.php" -exec /usr/bin/php8.1 -l {} \;

# Création des 6 tables XMLDB (sessions, tickets, referentiels, course_meta, enote_grades, kpi_snapshots)
sudo -u www-data /usr/bin/php8.1 /var/www/moodle/admin/cli/upgrade.php --non-interactive

# Purge des caches Moodle
sudo -u www-data /usr/bin/php8.1 /var/www/moodle/admin/cli/purge_caches.php
```

## 4. Configuration eNote & Tâche Cron Nocturne
1. Dans **Administration du site → Plugins → Plugins locaux → Tableau de bord OFPPT**, renseigner :
   - **URL API eNote OFPPT** (ex. `https://enote.ofppt.ma/api/v1/notes`)
   - **Jeton API eNote (Bearer Token)**
2. Exécuter une première fois la tâche planifiée pour calculer les sessions (timeout 30 min), synchroniser eNote et générer les snapshots nationaux :
```bash
sudo -u www-data /usr/bin/php8.1 /var/www/moodle/admin/cli/scheduled_task.php \
  --execute='\local_ofpptdashboard\task\aggregate_kpis_task'
```

## 5. Remise en service & Vérification
```bash
# Désactiver le mode maintenance
sudo -u www-data /usr/bin/php8.1 /var/www/moodle/admin/cli/maintenance.php --disable

# Lancer le benchmark de performance
sudo -u www-data /usr/bin/php8.1 /var/www/moodle/local/ofpptdashboard/cli/benchmark.php

# Vérifier l'accès HTTPS
curl -I https://olms.ofppt.ma/local/ofpptdashboard/index.php
```
