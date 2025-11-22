<div class="text-left">
    <h3>Titan Email Details</h3>

    {if $orderid}
        <p><strong>Order ID:</strong> {$orderid}</p>
    {else}
        <p>No order ID found yet. Provisioning may still be in progress.</p>
    {/if}

    {if $details.error}
        <p>Error fetching details: {$details.error}</p>
    {else}
        <pre>{json_encode($details, 128)}</pre>
    {/if}

    <h3>DNS Records</h3>

    {if $dns_records|@count > 0}

        <table class="table table-striped" style="max-width:600px;">
            <thead>
                <tr>
                    <th>Type</th>
                    <th>Name</th>
                    <th>Value</th>
                    <th>TTL</th>
                </tr>
            </thead>
            <tbody>
                {foreach from=$dns_records item=record}
                    <tr>
                        <td>{$record.type}</td>
                        <td>{$record.host}</td>
                        <td>{$record.value}</td>
                        <td>{$record.ttl}</td>
                    </tr>
                {/foreach}
            </tbody>
        </table>

    {else}

        <p>No DNS records found for this service.</p>

    {/if}
</div>