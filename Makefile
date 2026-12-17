# Docker shortcuts: nothing but Docker is needed on your machine.
#   make test                     unit + feature tests
#   make test CLIENT=predis       same, on predis
#   make test PHP=8.3             same, on another PHP version
#   make stress SEEDS=20          concurrency suite, once per seed

PHP    ?= 8.4
CLIENT ?= phpredis
SEEDS  ?= 20

export PHP_VERSION  := $(PHP)
export REDIS_CLIENT := $(CLIENT)

RUN := docker compose run --rm app

.DEFAULT_GOAL := help
.PHONY: help build install test test-concurrency stress analyse format format-check ci shell down clean

help: ## Show this help
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*## "} {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}'

build: ## Build the PHP image
	docker compose build app

install: ## Re-resolve dependencies (after changing composer.json or PHP)
	$(RUN) composer update --no-interaction --prefer-dist

test: ## Unit + feature tests (real Redis)
	$(RUN) composer test

test-concurrency: ## 8 queue workers, ~500 units, SIGKILL chaos, 16-process race
	$(RUN) composer test:concurrency

stress: ## Concurrency suite once per seed (SEEDS=20)
	$(RUN) sh -c 'for seed in $$(seq 1 $(SEEDS)); do echo "== seed $$seed"; WORK_REGISTRY_SEED=$$seed vendor/bin/pest --group=concurrency || exit 1; done'

analyse: ## PHPStan, level max
	$(RUN) composer analyse

format: ## Fix code style
	$(RUN) composer format

format-check: ## Check code style
	$(RUN) composer format:check

ci: analyse format-check test test-concurrency ## Everything CI runs (one PHP/client)

shell: ## Shell in the PHP container
	$(RUN) sh

down: ## Stop Redis
	docker compose down

clean: ## Stop everything and delete the dependency volumes
	docker compose down --volumes
