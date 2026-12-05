<?php

it('answers the health check used by load balancers and the CI', function () {
    $this->get('/up')->assertOk();
});
