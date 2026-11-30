#!/bin/bash
# Publie ce dossier sur GitHub (commit + push).
# Usage : ./publier.sh ["message du commit"]
set -e
cd "$(dirname "$0")"
VERSION=$(sed -n 's/^<!ENTITY version *"\([^"]*\)">.*/\1/p' vmnetworks.plg)
rm -f ../unraid-vmnetworks-maj.tar.gz   # archive de mise à jour déposée par Claude, si présente
chmod +x publier.sh build.py tests/run.sh tests/setup_env.sh tests/mock.py src/event/started src/router/entrypoint.sh 2>/dev/null || true

git pull -q --rebase --autostash origin main 2>/dev/null || true
git add -A
if git diff --cached --quiet; then
  echo "Rien de nouveau à publier (version $VERSION)."
else
  git commit -q -m "${1:-Version $VERSION}"
  echo "✔ Commit : $(git log --oneline -1)"
fi
git push -q origin main
echo "✔ Publié sur GitHub : version $VERSION"
echo
echo "Sur Unraid (terminal >_), d'ici quelques minutes (le temps que GitHub rafraîchisse son cache) :"
echo "  plugin update vmnetworks.plg"
