<?php

declare(strict_types=1);

/**
 * @var string $message
 * @var string $token
 */

?>
<section class="token-page">
    <h1>Authentication Required</h1>
    
    <p class="token-message">
        <?= e($message) ?>
    </p>

    <form action="" method="get" autocomplete="off" class="token-form">
        <div class="parameters">
            <label for="token">Token</label>
            <input 
                type="password" 
                name="token" 
                id="token" 
                placeholder="Enter your authentication token" 
                value="<?= e($token) ?>"
                autocomplete="off"
                required
            >
            <i class="info" title="Your admin authentication token from .env" tabindex="0" role="button" aria-label="More information about the token">i</i>
        </div>
        
        <button type="submit">Authenticate</button>
    </form>
</section>
