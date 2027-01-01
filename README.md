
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

Only if you want it to. The open source version has no built-in AI, and everything works without it. With the MCP Server plugin, you can connect an assistant you already use, like Claude or ChatGPT, or [an AI you run yourself](https://docs.leantime.io/ai/use-ai-safely/#what-if-you-run-the-ai-yourself). Leantime Cloud also has AI features built in. See the [AI guides](https://docs.leantime.io/ai/guides/).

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

## 🖥️ Run and update your server

You need PHP 8.2 or later, a database (MySQL 8.0+, MariaDB 10.6+ or PostgreSQL), and Apache or Nginx. The Docker image comes with everything but the database, and the quick start above sets that up too. See the full [system requirements](https://docs.leantime.io/installation/system-requirements/).

| I want to | Read |
| --- | --- |
| Install without Docker | [Package installation](https://docs.leantime.io/installation/package-installation/) or [shared hosting](https://docs.leantime.io/installation/shared-hosting/) |
| Use my own domain and HTTPS | [Reverse proxy](https://docs.leantime.io/installation/reverse-proxy/) |
| Change a setting | [Configuration](https://docs.leantime.io/installation/configuration/) |
| Update Leantime | [Upgrade guide](https://docs.leantime.io/installation/upgrade-guide/) |
| Fix a problem | [Common issues](https://docs.leantime.io/installation/common-issues/) |

Back up your database and files before every update.

## 🤓 Develop

You need `git`, `docker`, `make`, `composer`, `npm` and PHP 8.2 or later.

```sh
git clone https://github.com/Leantime/leantime.git
cd leantime
make run-dev
```

Open `http://localhost:5080` and follow the installer. The [development guide](https://docs.leantime.io/installation/development/) covers the test tools, Xdebug and a setup without Docker.

Before you open a pull request:

```sh
make fix-code-style     # code style
make phpstan            # static analysis
make unit-test          # unit tests
make acceptance-test    # browser tests
```

**Extend Leantime:** [build a plugin](https://docs.leantime.io/development/plugin-development/), use the [API](https://docs.leantime.io/api/usage/) or browse the [Marketplace](https://marketplace.leantime.io).

## 🫴 Contribute

We're glad you're here. You don't have to write code to help.

* **Code:** pick an [issue](https://github.com/Leantime/leantime/issues), comment that you're working on it and open a pull request. See [how to contribute](CONTRIBUTING.md).
* **New features:** talk to us on [Discord](https://discord.gg/4zMzJtAq9z) first. Some ideas fit better as a plugin.
* **Bugs:** [report a bug](https://github.com/Leantime/leantime/issues/new).
* **Translations:** fix or add words in [your language](https://docs.leantime.io/development/translations/).
* **Security:** please don't post security problems in public. Email security@leantime.io, or read our [security policy](SECURITY.md) first.

## 🛟 Get help

* **Free:** the [docs](https://docs.leantime.io) and the community on [Discord](https://discord.gg/4zMzJtAq9z).
* **From our team:** we can [install, update or set up Leantime](https://marketplace.leantime.io/product-category/services/technical/) on your server. There are also [support plans](https://leantime.io/priority-support/).
* **No server?** We can run it for you with [Leantime Cloud](https://leantime.io/pricing/) or [managed hosting](https://leantime.io/managed-hosting/).

Our support covers the newest version, installed with our Docker Compose file or the standard package. It doesn't cover unofficial versions, like the ones on Cloudron, Elestio or TurnKey.

## ⚖️ License

Leantime is licensed under AGPLv3.
This file forms part of the Leantime Software for which the following exception is added: Plugins within the `/app/Plugins` directory which may contain plugins licensed under other licenses including our enterprise license.

<img referrerpolicy="no-referrer-when-downgrade" src="https://static.scarf.sh/a.png?x-pxid=856e290f-a6e9-4fbd-9b95-a835e39a0492" />
