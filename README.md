
<div align="center">
<a href="https://leantime.io"><img src="https://leantime.io/wp-content/uploads/2023/03/leantime_logo.png" alt="Leantime Logo" width="300"/></a>

# Leantime&reg; 

Leantime is an open source project management system for non-project managers.<br />
We combine strategy, planning and execution while making it easy for everyone on the team to use.<br />
Built with ADHD, dyslexia and autism in mind. 🧠<br />

💪 As simple as Trello but as feature-rich as Jira<br />
🔄 A perfect alternative to ClickUp, Monday, or Asana<br />

**[Website](https://leantime.io)** · **[Docs](https://docs.leantime.io)** · **[Get started](#-get-started)** · **[Discord](https://discord.gg/4zMzJtAq9z)**

<a href="https://trendshift.io/repositories/2264" target="_blank"><img src="https://trendshift.io/api/badge/repositories/2264" alt="Leantime on Trendshift" style="width: 250px; height: 55px;" width="250" height="55"/></a>

[![Latest release](https://img.shields.io/github/v/release/leantime/leantime?style=flat-square)](https://github.com/Leantime/leantime/releases/latest)
[![License Badge](https://img.shields.io/github/license/leantime/leantime?style=flat-square)](https://www.gnu.org/licenses/agpl-3.0.en.html)
[![Docker Hub Badge](https://img.shields.io/docker/pulls/leantime/leantime?style=flat-square)](https://hub.docker.com/r/leantime/leantime)
![Github Downloads](https://img.shields.io/github/downloads/leantime/leantime/total)
[![Discord Badge](https://img.shields.io/discord/990001288026677318?label=Discord&style=flat-square)](https://discord.gg/4zMzJtAq9z)
![GitHub Sponsors](https://img.shields.io/github/sponsors/leantime)
<br />

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="public/assets/images/Screenshots/mywork-dark.png">
  <img alt="The My Work page in Leantime: four counters, to-dos grouped by due date and milestone, and a day calendar with planned time" src="public/assets/images/Screenshots/mywork.png">
</picture>

⭐ If you find Leantime useful, please star us on GitHub! ⭐

</div>

## 🚀 Features

Everything in this list is part of the free, open source version.

<table>
<tr>
<td width="50%" valign="top">

### ✅ Plan and do the work

* Kanban boards, timeline (Gantt), table, list and calendar views
* Subtasks and dependencies
* Milestones and sprints
* Time tracking and timesheets
* Plan your day on the calendar
* [Reminders](https://docs.leantime.io/using-leantime/reminders/) and a morning summary

</td>
<td width="50%" valign="top">

### 🎯 Set the direction

* Goals and metrics
* Project dashboards, reports and status updates
* Lean Canvas and Business Model Canvas
* SWOT and risk analysis
* Retrospectives, and more blueprints

</td>
</tr>
<tr>
<td width="50%" valign="top">

### 📚 Keep knowledge together

* Docs and wikis
* Idea boards
* Comments on everything
* Files, stored on your server or in S3
* Screen and webcam recording
* Search across your work

</td>
<td width="50%" valign="top">

### ⚙️ Run it your way

* [Import](https://docs.leantime.io/using-leantime/import-csv/) from Trello, Jira, Asana, ClickUp, monday.com, Microsoft Planner, CSV and Excel
* User roles and permissions for each project
* Two factor authentication, LDAP and OIDC
* Turn features on or off for each project
* Slack, Mattermost, Discord and Zulip
* Plugins and an API
* More than 40 languages

</td>
</tr>
</table>

**With a plugin**, you can also [connect your own AI assistant](https://docs.leantime.io/ai/guides/), like Claude or ChatGPT, and use the [phone app](https://docs.leantime.io/using-leantime/mobile-app/) with your own server.

## ⚡ Get started

**Try it without installing.** [Start a free trial of Leantime Cloud](https://accounts.leantime.io/accounts/register/). It lasts 14 days, and you don't need a card.

**Run it on your own server.** With [Docker](https://docs.docker.com/get-docker/), it takes about 10 minutes:

1. Download the files and make your settings file:

   ```sh
   git clone https://github.com/Leantime/docker-leantime.git
   cd docker-leantime
   cp sample.env .env
   ```

2. Open `.env` and change the sample passwords. `MYSQL_PASSWORD` and `LEAN_DB_PASSWORD` need the same value.

3. Start Leantime:

   ```sh
   docker compose up -d
   ```

4. Open `http://localhost:8080` and create your account. The first start can take a few minutes.

More ways to install: [Docker guide](https://docs.leantime.io/installation/docker/) · [Without Docker](https://docs.leantime.io/installation/package-installation/) · [One-click installs](https://docs.leantime.io/installation/one-click-installs/) · [Synology](https://docs.leantime.io/installation/synology/) · [Unraid](https://docs.leantime.io/installation/unraid/) · [Kubernetes](https://docs.leantime.io/installation/kubernetes/)

Coming from another tool? See [Move from Trello](https://docs.leantime.io/using-leantime/move-from-trello/), [Move from Jira](https://docs.leantime.io/using-leantime/move-from-jira/) or [import a file](https://docs.leantime.io/using-leantime/import-csv/).

## 📸 Screenshots

<table>
    <tr>
        <td width="50%"><img alt="A Kanban board with five columns, from New to Done. The cards show the due date, milestone, priority and person" src="public/assets/images/Screenshots/kanban.png" /><br /><b>Kanban board</b></td>
        <td width="50%"><img alt="The same Kanban board in dark mode, with light text on dark blue cards" src="public/assets/images/Screenshots/kanban-dark.png" /><br /><b>The same board in dark mode</b></td>
    </tr>
    <tr>
        <td width="50%"><img alt="A project dashboard with the latest to-dos, two status updates from the team and a progress chart at 33% done" src="public/assets/images/Screenshots/projectDashboard.png" /><br /><b>Project dashboard</b></td>
        <td width="50%"><img alt="A goal dashboard with six goals. Each one shows its metric, its progress and if it is on track or at risk" src="public/assets/images/Screenshots/goals.png" /><br /><b>Goals</b></td>
    </tr>
    <tr>
        <td width="50%"><img alt="A timeline (Gantt chart) with seven milestones in different colors. Arrows show which one depends on another" src="public/assets/images/Screenshots/timeline.png" /><br /><b>Milestones on a timeline</b></td>
        <td width="50%"><img alt="A week in the calendar, with events in blue and planned time for to-dos in green" src="public/assets/images/Screenshots/calendar.png" /><br /><b>Calendar</b></td>
    </tr>
    <tr>
        <td width="50%"><img alt="To-dos in a table, grouped by milestone, with status, effort, priority, person and due date" src="public/assets/images/Screenshots/table.png" /><br /><b>To-dos in a table</b></td>
        <td width="50%"><img alt="A page in Docs with opening hours in a table and lists, next to a menu with the other pages" src="public/assets/images/Screenshots/docs.png" /><br /><b>Docs and wikis</b></td>
    </tr>
    <tr>
        <td width="50%"><img alt="A timesheet for one week, with a row for each to-do and the hours for each day" src="public/assets/images/Screenshots/timesheet.png" /><br /><b>Timesheets</b></td>
        <td width="50%"><img alt="A SWOT board with cards for strengths, weaknesses, opportunities and threats" src="public/assets/images/Screenshots/swot.png" /><br /><b>SWOT analysis</b></td>
    </tr>
</table>

## ❓ Questions people ask

<details>
<summary><b>Is it really free?</b></summary>

Yes. The open source version is free under the AGPL-3.0 license, with no limit on people, projects or to-dos. Plugins are optional. [CalDAV Calendar Sync](https://docs.leantime.io/plugins/caldav/) is free and works with Nextcloud, Apple Calendar and others. Most other plugins are paid. See [what is included in each version](https://docs.leantime.io/getting-started/compare-open-source-and-cloud/).

</details>

<details>
<summary><b>Does it work offline?</b></summary>

Yes, on your own server. Once it's installed, your team can use Leantime on a network without internet. Each device still needs to reach your server. Phone notifications, and installing or updating plugins, need a connection. See [Run Leantime on a private network](https://docs.leantime.io/installation/private-network/).

</details>

<details>
<summary><b>Does it use AI?</b></summary>

Only if you want it to. The open source version has no built-in AI, and everything works without it. With the MCP Server plugin, you can connect an assistant you already use, like Claude or ChatGPT. Leantime Cloud also has AI features built in. See the [AI guides](https://docs.leantime.io/ai/guides/).

</details>

<details>
<summary><b>Is there telemetry?</b></summary>

Yes, one anonymous summary a day with counts and version numbers. You can turn it off in Company Settings. See [what is in it](https://docs.leantime.io/installation/configuration/#telemetry).

</details>

<details>
<summary><b>Is there a phone app?</b></summary>

Yes, for iPhone and Android. To use it with your own server, you need the Advanced Authentication plugin. See the [phone app](https://docs.leantime.io/using-leantime/mobile-app/).

</details>

<details>
<summary><b>Can we sign in with our company login?</b></summary>

Yes. OIDC and LDAP are included. SAML and sign-in with Google, Microsoft and others need the Advanced Authentication plugin. See [sign-in providers](https://docs.leantime.io/installation/sign-in-providers/).

</details>

<details>
<summary><b>What does “built with ADHD, dyslexia and autism in mind” mean?</b></summary>

We evaluate our pages for cognitive load, follow principles from motivational science, and recognize that productivity is not linear. This looks like:

- **One place to start.** My Work brings your to-dos from all your projects together.
- **A reason for the work.** Link milestones to goals, and see how the work moves them.
- **Plans that can change.** Put to-dos on your calendar, and move them when the day goes differently.
- **Less to look at.** Turn off the features a project does not need, or choose the calmer Less theme.
- **Comfortable reading.** Choose the Atkinson Hyperlegible font or dark mode. If your device is set to reduce motion, Leantime follows it.

See [Accessibility](https://docs.leantime.io/using-leantime/accessibility/) for more.

</details>

<details>
<summary><b>How do I update, back up or get my data out?</b></summary>

See the [upgrade guide](https://docs.leantime.io/installation/upgrade-guide/), [backup and restore](https://docs.leantime.io/installation/backup-restore/) and [export your data](https://docs.leantime.io/using-leantime/export-data/).

</details>

### ❗System Requirements ###

* PHP 8.2+
* MySQL 8.0+ or MariaDB 10.6+
* Apache or Nginx (IIS works with some modifications)
* PHP Extensions:
* BC Math (bcmath)
* Ctype
* cURL
* DOM
* Exif
* Fileinfo
* Filter
* GD
* Hash
* LDAP
* Multibyte String (mbstring)
* MySQL
* OPcache
* OpenSSL
* PCNTL
* PCRE
* PDO
* Phar
* Session
* Tokenizer
* Zip
* SimpleXML
<br /><br />

### ️⚡️ Installation (Production) ###

There are two main ways to install LeanTime for production. The first of which is to install all needed pieces of the system locally. The second is to use the officially supported Docker image.

#### Local Production Installation ####

* Download latest release package (file is called: Leantime-vx.x.x.zip) from the <a href="https://github.com/Leantime/leantime/releases">release page</a>
* Create an empty MySQL database
* Upload the entire directory to your server 
* Point your domain root to the `public/` directory
* Rename `config/sample.env` to `config/.env`
* Fill in your database credentials (username, password, host, dbname) in `config/.env`
* Navigate to `<yourdomain.com>/install`
* Follow instructions to install database and set up first user account

##### IIS Installation Notes #####

Whilst the steps above are applicable to Internet Information Services (IIS), there is an additional configuration change that may be required in IIS to ensure full functionality - you need to allow the PATCH method:

* Open IIS
* Expand the server and sites on the left and select the LeanTime site
* Double click on `Handler Mappings`
* Double click on the PHP handler mapping that is used by the site
* Click `Request Restrictions…`
* Click the `Verbs` tab
* In the `One of the following verbs` text box, add `PATCH` - for example: `GET,HEAD,POST,PATCH`
* Click `OK`
* In the `Executable (optional)` text box, put a double quote character (`“`) at the start and at the end of the path to the `php-cgi.exe` file (_this isn't needed if the path doesn't have a space in it_)
* Click `OK`
* A popup will appear asking if you want to create a FastCGI application - click `Yes`

Note: You may need to repeat this when you upgrade PHP.

#### Production Installation via Docker ####

We maintain an official <a href="https://hub.docker.com/r/leantime/leantime">Docker image on dockerhub</a>. 
To run the image enter your MySQL credentials and execute. You can pass in all the configuration variables from .env

```
docker run -d --restart unless-stopped -p 8080:8080 --network leantime-net \
-e LEAN_DB_HOST=mysql_leantime \
-e LEAN_DB_USER=admin \
-e LEAN_DB_PASSWORD=321.qwerty \
-e LEAN_DB_DATABASE=leantime \
-e LEAN_EMAIL_RETURN=changeme@local.local \
--name leantime leantime/leantime:latest
```

Unless you have a database defined somewhere else you should use our [docker-compose file](https://github.com/Leantime/docker-leantime/blob/master/docker-compose.yml). 

Once started you can go to `<yourdomain.com>/install` and run the installation script.

**Important: If you are planning to use plugins you need to mount the plugin folder `plugins:/var/www/html/app/Plugins` and ensure the www-data user has access to it. Otherwise installation may fail or plugins will be removed after a restart**

##### Docker Installation Notes #####

If you intend to place Leantime behind a reverse proxy (nginx, etc.) to handle custom domain name resolution and SSL offloading, you will need to set the following environment variable in docker
```
-e LEAN_APP_URL=https://yourdomain.com \
```
* Update yourdomain.com to your custom domain name.
<br /><br />
### 🤓 Installation (Development) ###

There are two ways to install a development setup of LeanTime. The first (but most technical) is to install all pieces of the system locally. The second (and preferred method) is to use a docker containerized development environment.

#### Local Development Installation ####

* Clone repository to your local server
* Create MySQL database
* Run webpack builder via `make build-dev`
* Point your local domain to the `public/` directory
* Rename `config/sample.env` to `config/.env`
* Fill in your database credentials (username, password, host, dbname) in `config/.env`
* Navigate to `<localdomain>/install`
* Follow instructions to install database and user account

#### Development Installation via Docker ####

For development, we use a dockerized development environment. You will need to have ``docker``, ``docker compose``, ``make``, ``composer``, ``git`` and ``npm`` installed.

* Notes for Windows Environments:
    - Run all commands within the git bash terminal in order to utilize unix specific commands
    - If installing php from a zip file, make sure to configure php.ini
    It does not exist initially, so copy C:\php\php.ini-development to C:\php\php.ini. You will also need to edit php.ini in a text editor and enable all needed extensions for the build process. You can find these by running the make commands and looking for any extensions that error out as missing. You can enable them by searching php.ini for the extension that will look like: `;extension=gd` and removing the semicolon. 

In order to build the development docker image, in the root of this repository, run a primer with

```make clean build```

afterwards, run 

```make run-dev```

this will start the development server on port 5080.

The dev environment provides a MySQL server, mail server, s3 server, and should be good to go for your needs out of the box. The basic configuration of the development environment is already defined in the composer file. You can create .env file inside of `config/.env` to augment the base configuration by setting some of the configs out of sample.env). **Important: Don't update the database information as this will disconnect the app from the docker database**. The applications you get are as follows

* [http://localhost:5080](http://localhost:5080) : leantime
* maildev - to check emails sent (web UI on container port 8081)
* s3ninja - to check s3 uploads (container port 8083). You need to enable this in the ``config/.env`` file by enabling s3
* MySQL (``leantime-db``, credentials ``leantime:leantime``, database ``leantime``)

maildev, s3ninja and MySQL are published on random free host ports. Look them up with e.g.
``docker compose --file .dev/docker-compose.yaml port maildev 8081``.

Additionally, Xdebug is enabled, but you will have to modify your 
IDE key in the ``.dev/xdebug.ini`` file(or alternatively, on your IDE). You also need to have port 9003 temporarily open on your firewall so you can utilize it effectively. This is because connections from docker to the host will count as external inbound connections
<br /><br />

### Run Tests

Static Analysis `make phpstan`<br />
Code Style `make test-code-style` (to fix code style automatically use `make fix-code-style`)<br />
Unit Tests `make unit-test`<br />
Acceptance Tests `make acceptance-test`<br /> (requires docker)

You can test individual acceptance test groups directly using:<br />
For api: <br />
`docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept run -g api --steps`<br />
For timesheets: <br />
`docker compose --file .dev/docker-compose.yaml --file .dev/docker-compose.tests.yaml exec leantime-dev php vendor/bin/codecept run -g timesheet --steps`<br />


###  🏗 Update ###

#### Manual
* Make sure to take a backup of your database and files
* Replace all files in your directory with the updated version
* If there were any database changes, the system will redirect you to `<yourdomain.com>/update`

#### CLI
* Run `php bin/leantime system:update` 

#### Docker
* Before updating, make sure your mysql container was started using a mounted volume, otherwise your content will be deleted
* Delete/Stop existing container
* Pull the latest docker image and rebuild using your compose file 


### Common Issues

Please refer to our [documentation](https://docs.leantime.io/installation/common-issues) about common issues found when installing or updating Leantime 

## 🔌 Extend Leantime ##

#### You can extend Leantime by:
- building your own plugin: [Plugin Docs](https://docs.leantime.io/development/plugin-development)
- using our json-rpc API: [API Docs](https://docs.leantime.io/api/usage)
- or by purchasing a plugin from our [marketplace](https://marketplace.leantime.io)


## 🛟 Let us install it for you. ##

Hassle free installation service in your environments. We can do full installations, updates, configurations or plugin installations. See our [Marketplace](https://marketplace.leantime.io/product-category/services/technical/) for details.<br/><br/>

## ☁️ Not interested in hosting yourself? Let us do it for you ##

We offer [managed hosting plans](https://leantime.io/managed-hosting/) as well as a [SaaS product](https://leantime.io/pricing/) so you can get all the benefits of Leantime without the hassle.
Head to [leantime.io](https://leantime.io/) for more information.
<br /><br />

## 🤙 Need technical support? ##

We can help you set up Leantime in your environment and customize it to your needs. Our support plans are [outlined on our website](https://leantime.io/priority-support/).

Please note: We currently only support the official Leantime docker compose and standard installations. 
We only offer support for the most recent version. 

We do not offer support for Cloudron, Elestio, Turnkey, or other external distribution platforms sharing unofficial versions of Leantime. 

## 🫴 Contributing

We're excited you are interested in contributing to Leantime. We want to make sure you have a great experience contributing to Leantime and that the new features you build will make it into core. 
<br />

### 🪲 Bugs

Find an issue on Github (or create a new one) add your name to it or comment that you will be working on it. Once fixed, create a  Pull Request.

### 🔒 Security

Found a security problem? Please don't post it in public. Email security@leantime.io, or read our [security policy](SECURITY.md) first.

### New Features in Core

If you have an idea about new features please reach out to us on Discord. This is where we coordinate feature development and discuss whether core is the right place to add your new features (Plugins is the alternative). 

### 🌏 Translations

Leantime's translations are in `app/Language/`, one file per language. To fix or improve a translation, edit your language's file and open a pull request. See [Translate Leantime](https://docs.leantime.io/development/translations/) for the steps.

### 👥 Community Support

* Documentation [https://docs.leantime.io](https://docs.leantime.io)
* Community Chat [Discord](https://discord.gg/4zMzJtAq9z)
* File a bug report [https://github.com/Leantime/leantime/issues/new](https://github.com/Leantime/leantime/issues/new)
* Translations [https://docs.leantime.io/development/translations/](https://docs.leantime.io/development/translations/)
<br /><br />
## ⚖️ LICENSE Exceptions

Leantime is licensed under AGPLv3.
This file forms part of the Leantime Software for which the following exception is added: Plugins within the `/app/Plugins` directory which may contain plugins licensed under other licenses including our enterprise license.

<img referrerpolicy="no-referrer-when-downgrade" src="https://static.scarf.sh/a.png?x-pxid=856e290f-a6e9-4fbd-9b95-a835e39a0492" />
