<div class="panel panel-default">
    <div class="panel-heading">
        <h3 class="panel-title">Zeus Subscription Details</h3>
    </div>
    <div class="panel-body">
        {if $error}
            <div class="alert alert-warning">{$error|escape}</div>
        {/if}

        <table class="table table-striped">
            <tbody>
                <tr>
                    <th style="width: 30%;">Server</th>
                    <td><code>{$serverHost|escape}</code></td>
                </tr>
                <tr>
                    <th>Username</th>
                    <td><code>{$username|escape}</code></td>
                </tr>
                <tr>
                    <th>Password</th>
                    <td>
                        <details>
                            <summary style="cursor: pointer;">Show password</summary>
                            <code style="display: inline-block; margin-top: 6px;">{$password|escape}</code>
                        </details>
                    </td>
                </tr>
                {if $line}
                    <tr>
                        <th>Status</th>
                        <td>
                            {if $isExpired}
                                <span class="label label-warning">Expired</span>
                            {elseif $line.enabled && !$line.blocked}
                                <span class="label label-success">Active</span>
                            {else}
                                <span class="label label-danger">Suspended</span>
                            {/if}
                        </td>
                    </tr>
                    <tr>
                        <th>Device Type</th>
                        <td>{$line.device_type|escape|upper}</td>
                    </tr>
                    <tr>
                        <th>Max Connections</th>
                        <td>{$line.max_connections|escape}</td>
                    </tr>
                    {if $line.expires_at}
                        <tr>
                            <th>Expires At</th>
                            <td>{$line.expires_at|escape}</td>
                        </tr>
                    {/if}
                {/if}
            </tbody>
        </table>
    </div>
</div>
