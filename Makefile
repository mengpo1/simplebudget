# Common entry point. Every target returns a meaningful exit code.
# Application targets (dev, test, test-finance, ...) arrive with LOT-01: none is faked here.
PYTHON ?= python3
TESTS  ?= test_*.py

.PHONY: bootstrap lint check test-harness ci claude-check upstream

bootstrap: ## Check the tools and install the Git hooks (this repository's config only)
	@harness/scripts/bootstrap.sh

lint: ## Syntax of the harness scripts (shellcheck when available)
	@for f in harness/hooks/*; do sh -n "$$f" || exit 1; done
	@for f in harness/scripts/*.sh; do bash -n "$$f" || exit 1; done
	@$(PYTHON) -c "import ast, sys; [ast.parse(open(f, encoding='utf-8').read(), f) for f in sys.argv[1:]]" \
		harness/scripts/*.py harness/tests/*.py
	@if command -v shellcheck >/dev/null; then shellcheck harness/hooks/* harness/scripts/*.sh; \
		else echo "lint: shellcheck absent — NON EXÉCUTÉ (syntaxe seule vérifiée)"; fi

check: lint ## Static controls: harness structure, secrets, disabled or weakened tests
	@$(PYTHON) harness/scripts/check_harness.py
	@$(PYTHON) harness/scripts/scan_secrets.py --all
	@$(PYTHON) harness/scripts/check_tests.py

test-harness: ## Self-tests of the protections
	@$(PYTHON) -m unittest discover -s harness/tests -p '$(TESTS)'

ci: check test-harness ## Everything the CI runs

claude-check: ## Real Claude Code loading of instructions, agents, skills and guard (uses tokens; not in CI)
	@$(PYTHON) harness/scripts/claude_check.py

upstream: ## Fetch the upstream sources read-only at the commits pinned in docs/UPSTREAM.md
	@harness/scripts/upstream_fetch.sh
