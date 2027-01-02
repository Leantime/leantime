VERSION := $(shell grep "appVersion" ./app/Core/Configuration/AppSettings.php |awk -F' = ' '{print substr($$2,2,length($$2)-3)}')
TARGET_DIR:= ./target/leantime
DESC:=$(shell git log -1 --pretty=%B)

DOCS_DIR:= ./builddocs
DOCS_REPO:= git@github.com:Leantime/docs.git
RUNNING_DOCKER_CONTAINERS:= $(shell docker ps -a -q)
RUNNING_DOCKER_VOLUMES:= $(shell docker volume ls -q)

# The unit suite runs as this many separate processes. In one process it runs out of memory
# under CI's 1 GB PHP limit as it grows (#4167). Every shard runs; the target fails if any did.
# Must be a whole number from 1 to 99 (see check-unit-shards).
UNIT_SHARDS ?= 3

install-deps-dev:
	npm install
	composer install

install-deps:
	npm install
	composer install --no-dev --optimize-autoloader --prefer-dist

build: install-deps clear-cache
	npx mix --production
	node generateBlocklist.mjs

build-dev: install-deps-dev clear-cache
	npx mix
	node generateBlocklist.mjs

package: clean build
	mkdir -p $(TARGET_DIR)

	#copy code files
	cp -R ./app $(TARGET_DIR)
	cp -R ./config $(TARGET_DIR)
	cp -R ./bin $(TARGET_DIR)
	cp -R ./bootstrap $(TARGET_DIR)
	cp -R ./public $(TARGET_DIR)
	cp -R ./vendor $(TARGET_DIR)

	#create empty cache and storage folders
	mkdir -p $(TARGET_DIR)/storage
	mkdir -p $(TARGET_DIR)/storage/framework
	mkdir -p $(TARGET_DIR)/storage/framework/cache
	mkdir -p $(TARGET_DIR)/storage/framework/sessions
	mkdir -p $(TARGET_DIR)/storage/framework/views

	#prepare log file
	mkdir -p $(TARGET_DIR)/storage/logs
	touch $(TARGET_DIR)/storage/logs/leantime.log

	mkdir -p $(TARGET_DIR)/userfiles
	touch   $(TARGET_DIR)/userfiles/.gitkeep


	rm -rf $(TARGET_DIR)/config/.env
	rm -rf $(TARGET_DIR)/public/theme/*/css/custom.css

	# Remove user files
	rm -rf $(TARGET_DIR)/app/Plugins/*

	# Remove user files
	rm -rf $(TARGET_DIR)/userfiles/*
	rm -rf $(TARGET_DIR)/public/userfiles/*

	# Removing unneeded items for release
	rm -rf $(TARGET_DIR)/public/dist/images/Screenshots

	# Strip vendor bloat (#3330): composer source-fallback installs ship .git dirs
	# and aws-sdk build/test artifacts that ballooned releases from ~50MB to ~860MB
	find $(TARGET_DIR)/vendor -type d -name ".git" -prune -exec rm -rf {} +
	rm -rf $(TARGET_DIR)/vendor/aws/aws-sdk-php/build
	rm -rf $(TARGET_DIR)/vendor/aws/aws-sdk-php/features
	rm -rf $(TARGET_DIR)/vendor/aws/aws-sdk-php/tests
	rm -rf $(TARGET_DIR)/vendor/aws/aws-sdk-php/.changes

	# Removing javascript directories
	find  $(TARGET_DIR)/app/Domain/ -depth -maxdepth 2 -name "js" -exec rm -rf {} \;

	# Removing un-compiled javascript files
	find $(TARGET_DIR)/public/dist/js/ -depth -mindepth 1 ! -name "*compiled*" -exec rm -rf {} \;

	#create zip files
	cd target/leantime && zip -r -X ../"Leantime-v$(VERSION)$$1.zip" .
	cd target/leantime && tar -zcvf ../"Leantime-v$(VERSION)$$1.tar.gz" .

gendocs: # Requires github CLI (brew install gh)
	# Delete the temporary docs directory if exists
	rm -rf $(DOCS_DIR)

	# Make a temporary directory for docs
	mkdir -p $(DOCS_DIR)

	# Clone the docs
	git clone $(DOCS_REPO) $(DOCS_DIR)

	# Generate the docs
	phpDocumentor --config=phpdoc.xml
	phpDocumentor --config=phpdoc-api.xml

	php vendor/bin/leantime-documentor parse app --format=markdown --template=templates/markdown.php --output=builddocs/technical/hooks.md --memory-limit=-1

pushdocs:
	# create pull request
	cd $(DOCS_DIR) && git switch -c "release/$(VERSION)"
	cd $(DOCS_DIR) && git add -A
	cd $(DOCS_DIR) && git commit -m "Generated docs release $(VERSION)"
	cd $(DOCS_DIR) && git push --set-upstream origin "release/$(VERSION)"
	cd $(DOCS_DIR) && gh pr create --title "release/$(VERSION) --body "

	# Delete the temporary docs directory
	rm -rf $(DOCS_DIR)

clean:
	rm -rf $(TARGET_DIR)

run-dev: build-dev
	docker compose --file .dev/docker-compose.yaml up --detach --build --remove-orphans

acceptance-test: build-dev
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml up --detach --build --remove-orphans
	# The checkout belongs to the host's user; the web server (www-data) writes uploads and
	# import files to userfiles/ (the default disk when S3 is off), so it gets that folder.
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec -u root leantime-dev sh -c 'mkdir -p userfiles && chown -R www-data:www-data userfiles'
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept clean
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept build
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept run Acceptance --steps

# The shard check runs before the build, also under make -j: build-dev starts from the recipe.
unit-test: check-unit-shards
	$(MAKE) build-dev
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml up --detach --build --remove-orphans
	# Without Node the tests of our JavaScript would be skipped without a word.
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev node --version
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept build
	status=0; shard=1; while [ $$shard -le $(UNIT_SHARDS) ]; do \
		echo "Unit tests, shard $$shard of $(UNIT_SHARDS)"; \
		docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept run Unit --steps --shard $$shard/$(UNIT_SHARDS) || status=1; \
		shard=$$((shard + 1)); \
	done; exit $$status

# Fails unless UNIT_SHARDS is a whole number from 1 to 99, so a bad value can't skip every test.
# A pattern, not a numeric comparison: an out-of-range number can't make the test error out.
check-unit-shards:
	@case "$(UNIT_SHARDS)" in [1-9]|[1-9][0-9]) ;; *) echo "UNIT_SHARDS must be a whole number from 1 to 99, not '$(UNIT_SHARDS)'."; exit 1;; esac

api-test: build-dev
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml up --detach --build --remove-orphans
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept build
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept run Api --steps

acceptance-test-ci: build-dev
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml up --detach --build --remove-orphans
	# The checkout belongs to the host's user; the web server (www-data) writes uploads and
	# import files to userfiles/ (the default disk when S3 is off), so it gets that folder.
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec -u root leantime-dev sh -c 'mkdir -p userfiles && chown -R www-data:www-data userfiles'
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept build
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept run Acceptance --steps

# The acceptance tests on PostgreSQL. The database service keeps its name, only what runs in it changes.
acceptance-test-pgsql-ci: build-dev
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml --file .dev/docker-compose.pgsql.yaml up --detach --build --remove-orphans
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml --file .dev/docker-compose.pgsql.yaml exec -u root leantime-dev sh -c 'mkdir -p userfiles && chown -R www-data:www-data userfiles'
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml --file .dev/docker-compose.pgsql.yaml exec leantime-dev php vendor/bin/codecept build
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml --file .dev/docker-compose.pgsql.yaml exec leantime-dev php vendor/bin/codecept run Acceptance --env pgsql --steps

bearer-api-test-ci: build-dev
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml up --detach --build --remove-orphans
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept build
	docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept run Acceptance --group bearer-api --steps

codesniffer:
	./vendor/squizlabs/php_codesniffer/bin/phpcs app -d memory_limit=1048M

codesniffer-fix:
	./vendor/squizlabs/php_codesniffer/bin/phpcbf app -d memory_limit=1048M

get-version:
	@echo $(VERSION)

phpstan:
	./vendor/bin/phpstan analyse -c .phpstan/phpstan.neon --memory-limit 2G

update-carbon-macros:
	./vendor/bin/carbon macro Leantime\\Core\\Support\\CarbonMacros app/Core/Support/CarbonMacros.php

test-code-style:
	./vendor/bin/pint --test --config .pint/pint.json

fix-code-style:
	./vendor/bin/pint --config .pint/pint.json

clear-cache:
	rm -rf ./bootstrap/cache/*.php
	rm -rf ./storage/framework/composerPaths.php
	rm -rf ./storage/framework/viewPaths.php

	find ./storage/framework/cache -type f ! -name '.gitignore' -delete
	find ./storage/framework/cache -type d -empty -delete

	find ./storage/framework/sessions -type f ! -name '.gitignore' -delete
	find ./storage/framework/sessions -type d -empty -delete

	find ./storage/framework/views -type f ! -name '.gitignore' -delete
	find ./storage/framework/views -type d -empty -delete


.PHONY: install-deps build-js build package clean run-dev check-unit-shards
