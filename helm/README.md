<div align="center">
<img src="https://leantime.io/logos/leantime-logo-transparentBg-landscape-1500.png" alt="Leantime Logo" width="300"/><img src="https://cncf-branding.netlify.app/img/projects/helm/icon/color/helm-icon-color.svg" width=6% />

Leantime is a lean open source project management system for startups and innovators. <br />It's an alternative to ClickUp, Notion, and Asana.<br />[https://leantime.io](https://leantime.io)<br /></div>

# Introduction
This Helm Chart bootstraps a production-ready instance of Leantime in a Kubernetes cluster. To know more about Leantime and/or contribute to the development of the software, please refer to the root project [Leantime on GitHub](https://github.com/Leantime/leantime).

# Prerequisites
1. [x] Helm > v2 [installed](https://helm.sh/docs/using_helm/#installing-helm): `helm version`
2. [x] Kubernetes > 1.16.x
3. [x] Leantime Helm chart repository: `git clone https://github.com/Leantime/leantime`

# Deploying Leantime
To deploy Leantime clone this repository:
```bash
git clone https://github.com/Leantime/leantime
```
Prepare chart dependencies:
```bash
helm dependency build ./leantime/helm
```
Create a `values.yaml` file to override the default configurations. For convenience you can copy the default file in the `leantime/helm` directory into your current directory and modify it according to your needs (see configuring section). Then, deploy the application:
```bash
helm install leantime -f values.yaml ./leantime/helm
```

# What is kept when a pod is replaced
Everything in the database, and these folders, each on a volume of its own:

| Folder | What is in it |
|--------|---------------|
| `userfiles` | Files people upload |
| `public/userfiles` | Public files, such as the logo |
| `app/Plugins` | Plugins installed in Leantime |

Not kept: Leantime's log files (`storage/logs`), and who is signed in. People sign in again after the pod is replaced.

Leantime runs as user 1000. If your storage gives it volumes that only root can write to, uploads and installing plugins fail. Set `podSecurityContext.fsGroup` to `1000` then.

# Upgrading from chart 0.1.0
Chart 0.1.0 had no volume for `app/Plugins`: plugins were gone each time the pod was replaced, also during an upgrade. Version 0.2.0 adds the volume, and `helm upgrade` creates it. Leantime's data about your plugins (which ones, their settings) is in the database and stays.

If plugins are installed now, copy their files out before the upgrade and back after it:
```bash
POD=$(kubectl get pod -l app.kubernetes.io/name=leantime,app.kubernetes.io/instance=leantime -o jsonpath='{.items[0].metadata.name}')
kubectl cp "$POD":/var/www/html/app/Plugins ./leantime-plugins

helm upgrade leantime -f values.yaml ./leantime/helm --wait
kubectl wait --for=delete pod/"$POD" --timeout=120s

POD=$(kubectl get pod -l app.kubernetes.io/name=leantime,app.kubernetes.io/instance=leantime -o jsonpath='{.items[0].metadata.name}')
kubectl cp ./leantime-plugins/. "$POD":/var/www/html/app/Plugins
kubectl exec "$POD" -- php bin/leantime cache:clearAll
```
Plugins that are part of your own image keep working without this: they are copied to the volume when the pod starts.

To upgrade without the volume, set `persistence.plugins.enabled` to `false`. Switching it off later, or rolling back to chart 0.1.0, deletes the volume with the plugins on it.

# Configuring

| Key | Type | Default | Description |
|-----|------|---------|-------------|
| app.defaultTimezone | string | `"America/Los_Angeles"` | Sets the default Timezone |
| app.email.fromName | string | `""` | Sender display name of outgoing emails (defaults to "Leantime" when empty) |
| app.email.enabled | bool | `false` | Set to true if you want to use SMTP. If set to false, the default php mail() function will be used |
| app.email.return | string | `"leantime@cluster.local"` | Sets the email address to use for notifications and registrations |
| app.email.smtp.autoTLS | bool | `true` | Set autoTLS? |
| app.email.smtp.hosts | string | `""` | SMTP host |
| app.email.smtp.password | string | `""` | SMTP password |
| app.email.smtp.port | int | `587` | SMTP port |
| app.email.smtp.secure | string | `"STARTLS"` | Sets the SMTP security protocol (usually one of: TLS, SSL, STARTTLS) |
| app.email.smtp.username | string | `""` | SMTP username |
| app.language | string | `"en-US"` | Sets application language |
| app.ldap.DN | string | `""` | Location of users, example: CN=users,DC=example,DC=com |
| app.ldap.baseDN | string | `""` | Base DN, example: DC=example,DC=com |
| app.ldap.defaultRoleKey | string | `""` | Sets the default role for users when they are first created |
| app.ldap.enabled | bool | `false` | Set to true if you want to use LDAP |
| app.ldap.groupAssignment | string | `""` | Default role assignments upon first login |
| app.ldap.host | string | `""` | FQDN |
| app.ldap.keys | string | `""` | Default ldap keys in your directory |
| app.ldap.port | int | `389` | Sets LDAP port |
| app.ldap.type | string | `""` | Select the correct directory type. Currently Supported: OL - OpenLdap, AD - Active Directory |
| app.ldap.userDomain | string | `""` | Domain after ldap, example @example.com |
| app.pluginsReadOnly | bool | `false` | Set to true when several installs share one app/Plugins folder: plugins can then be turned on and off, but not installed, updated or deleted (LEAN_PLUGINS_READ_ONLY) |
| app.s3.bucket | string | `""` | S3 bucket |
| app.s3.enabled | bool | `false` | Set to true if you want to use S3 instead of local files |
| app.s3.endpoint | string | `""` | S3 endpoint |
| app.s3.folderName | string | `""` | Sets the foldername within S3 (can be empty) |
| app.s3.key | string | `""` | S3 key |
| app.s3.region | string | `""` | S3 region |
| app.s3.secret | string | `""` | S3 secret |
| app.s3.usePathStyleEndpoint | string | `"false"` | Sets wether or not use path-style endpoint |
| app.session.expiration | int | `28800` | Session expiration |
| app.session.password | string | `"changeme"` | Salting sessions. Replace with a strong password |
| app.sitename | string | `"Leantime"` | Sets the name for the instance |
| app.trustedProxies | string | `""` | Proxies allowed to set X-Forwarded-* headers (`LEAN_TRUSTED_PROXIES`). Empty trusts loopback and private subnets |
| app.url | string | `""` | Public base URL, e.g. `https://pm.example.com` (`LEAN_APP_URL`). Set it when TLS terminates at an ingress/proxy |
| autoscaling.enabled | bool | `false` |  |
| autoscaling.maxReplicas | int | `100` |  |
| autoscaling.minReplicas | int | `1` |  |
| autoscaling.targetCPUUtilizationPercentage | int | `80` |  |
| fullnameOverride | string | `""` | Ovverrides the fullname of the kubernetes object names for this release |
| image.pullPolicy | string | `"IfNotPresent"` | The pull policy of the Leantime OCI image applied to the deployment |
| image.repository | string | `"leantime/leantime"` | OCI image repository of the Leantime application |
| image.tag | string | `"latest"` | Overrides the image tag whose default is the chart appVersion |
| imagePullSecrets | list | `[]` | The pull secrets to be used if you want to use a Leantime application image hosted in a private registry |
| ingress.annotations | object | `{}` |  |
| ingress.className | string | `""` |  |
| ingress.enabled | bool | `false` |  |
| ingress.hosts[0].host | string | `"chart-example.local"` |  |
| ingress.hosts[0].paths[0].path | string | `"/"` |  |
| ingress.hosts[0].paths[0].pathType | string | `"ImplementationSpecific"` |  |
| ingress.tls | list | `[]` |  |
| mariadb.auth.database | string | `"leantime"` | Database name |
| mariadb.auth.password | string | `"changeme"` | Database password |
| mariadb.auth.rootPassword | string | `"changeme"` | Database root password |
| mariadb.auth.username | string | `"leantime"` | Database username |
| mariadb.enabled | bool | `true` |  |
| mariadb.image.registry | string | `"docker.io"` | MariaDB image registry |
| mariadb.image.repository | string | `"bitnamilegacy/mariadb"` | MariaDB image (Bitnami moved versioned tags out of `bitnami/mariadb`) |
| mariadb.image.tag | string | `"10.6.12-debian-11-r9"` | MariaDB image tag |
| nameOverride | string | `""` | Overrides the name of the chart |
| nodeSelector | object | `{}` |  |
| persistence.enabled | bool | `true` | Enables or disables the persistence |
| persistence.plugins.enabled | bool | `true` | Keeps the plugins installed in Leantime (app/Plugins) on a volume. Without it they are gone when the pod is replaced |
| persistence.plugins.size | string | `"1Gi"` | Sets the size of the PV for the plugins |
| persistence.size | string | `"5Gi"` | Sets the size of the PVs for Leantime's public and private userfiles |
| persistence.storageClass | string | `"standard"` | Sets the storage class for Leantime's volumes |
| podAnnotations | object | `{}` |  |
| podSecurityContext | object | `{}` |  |
| replicaCount | int | `1` |  |
| resources | object | `{}` |  |
| securityContext | object | `{}` |  |
| service.port | int | `80` |  |
| service.type | string | `"ClusterIP"` |  |
| serviceAccount.annotations | object | `{}` |  |
| serviceAccount.create | bool | `false` |  |
| serviceAccount.name | string | `""` |  |
| tolerations | list | `[]` |  |