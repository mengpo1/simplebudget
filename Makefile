# Common entry point. Every target returns a meaningful exit code.
PYTHON ?= python3
TESTS  ?= test_*.py

.PHONY: bootstrap dev test lint check test-harness ci claude-check upstream

bootstrap: ## Check the tools, install the Git hooks and the PHP dependencies, create .env with an application key
	@harness/scripts/bootstrap.sh

dev: ## Build and start the application and PostgreSQL with Docker Compose (http://localhost:8080)
	docker compose up --build

test: ## Application tests (PHPUnit) on the dedicated PostgreSQL database; start it with `docker compose up -d db`
	@php artisan test

lint: ## Code style (Pint), static analysis (PHPStan/Larastan when installed) and syntax of the harness scripts
	@vendor/bin/pint --test
	@if [ -x vendor/bin/phpstan ]; then vendor/bin/phpstan analyse --no-progress --memory-limit=1G; \
		else echo "lint: PHPStan/Larastan absent — NON EXÉCUTÉ ici (exécuté par la CI)"; fi
	@for f in harness/hooks/*; do sh -n "$$f" || exit 1; done
	@for f in harness/scripts/*.sh docker/*.sh docker/postgres/*.sh; do bash -n "$$f" || exit 1; done
	@$(PYTHON) -c "import ast, sys; [ast.parse(open(f, encoding='utf-8').read(), f) for f in sys.argv[1:]]" \
		harness/scripts/*.py harness/tests/*.py
	@if command -v shellcheck >/dev/null; then shellcheck harness/hooks/* harness/scripts/*.sh docker/*.sh docker/postgres/*.sh; \
		else echo "lint: shellcheck absent — NON EXÉCUTÉ (syntaxe seule vérifiée)"; fi

check: lint ## Static controls: lint, harness structure, secrets, disabled or weakened tests, absence assertions that can no longer fail
	@$(PYTHON) harness/scripts/check_harness.py
	@$(PYTHON) harness/scripts/scan_secrets.py --all
	@$(PYTHON) harness/scripts/check_tests.py
	@$(PYTHON) harness/scripts/check_absent_texts.py

test-harness: ## Self-tests of the harness protections
	@$(PYTHON) -m unittest discover -s harness/tests -p '$(TESTS)'

ci: check test-harness test ## Everything the CI runs on the code (the CI adds static analysis and the Docker build)

claude-check: ## Real Claude Code loading of instructions, agents, skills and guard (uses tokens; not in CI)
	@$(PYTHON) harness/scripts/claude_check.py

upstream: ## Fetch the upstream sources read-only at the commits pinned in docs/UPSTREAM.md
	@harness/scripts/upstream_fetch.sh
