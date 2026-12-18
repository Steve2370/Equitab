#!/bin/sh
# Mutation testing du code métier d'Equitab avec Infection (PHP 8.4 + pcov).
# Usage : scripts/qa/mutation.sh [fichiers…]   (par défaut : montants, accès, remboursements)
# Rapports : .qa/infection.json, .qa/infection.log
set -eu
cd "$(dirname "$0")/../.."
mkdir -p .qa
PHAR=.qa/infection.phar
[ -f "$PHAR" ] || curl -fsSLo "$PHAR" https://github.com/infection/infection/releases/download/0.35.16/infection.phar
if [ "$#" -eq 0 ]; then
    set -- app/Support/Currency.php app/Support/MoneyFormatter.php app/Support/BillingCurrencies.php \
        app/Support/Countries.php app/Models/Group.php app/Features/Group/Services/GroupDraftData.php \
        app/Features/Group/Services/GroupVisibility.php app/Features/Group/Services/GroupAccess.php \
        app/Jobs/RecalculateGroupPrices.php app/Features/Payment/Services/PaymentRefundService.php \
        app/Features/Payment/Services/BillingReconciliationService.php \
        app/Features/Reports/Services/CurrencyReportService.php app/Features/Group/Services/PublishGroupDraft.php
fi
exec php -d pcov.enabled=1 -d pcov.directory="$PWD/app" -d memory_limit=2G "$PHAR" \
    --threads="${QA_THREADS:-4}" --only-covering-test-cases --no-progress "$@"
