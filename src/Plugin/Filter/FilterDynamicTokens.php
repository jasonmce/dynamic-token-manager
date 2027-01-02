<?php

namespace Drupal\dynamic_token_manager\Plugin\Filter;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\dynamic_token_manager\DynamicTokenSpanRenderer;
use Drupal\dynamic_token_manager\Plugin\DynamicTokenManager;
use Drupal\filter\FilterProcessResult;
use Drupal\filter\Plugin\FilterBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @Filter(
 *   id = "dynamic_tokens",
 *   title = @Translation("Dynamic Tokens"),
 *   description = @Translation("Replaces [dynamic:{id}] with live-updating spans."),
 *   type = Drupal\filter\Plugin\FilterInterface::TYPE_TRANSFORM_REVERSIBLE
 * )
 */
final class FilterDynamicTokens extends FilterBase {

  protected EntityTypeManagerInterface $entityTypeManager;
  protected DynamicTokenManager $pluginManager;

  public function __construct(array $configuration, $plugin_id, $plugin_definition) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->entityTypeManager = \Drupal::entityTypeManager();
    $this->pluginManager = \Drupal::service('plugin.manager.dynamic_token');
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->pluginManager = $container->get('plugin.manager.dynamic_token');
    return $instance;
  }

  public function process($text, $langcode) {
    $result = new FilterProcessResult($text);
    if (!preg_match_all('/\[dynamic:([a-z0-9_]+)\]/', $text, $matches, PREG_SET_ORDER)) {
      return $result;
    }

    $ids = array_values(array_unique(array_map(fn($m) => $m[1], $matches)));
    $storage = $this->entityTypeManager->getStorage('dynamic_token_instance');
    $result->addCacheTags($this->entityTypeManager->getDefinition('dynamic_token_instance')->getListCacheTags());
    $instances = $storage->loadMultiple($ids);
    if (!$instances) {
      return $result;
    }

    $attachments = ['library' => ['dynamic_token_manager/base']];
    $min_speed = Cache::PERMANENT;

    $replacements = [];
    foreach ($instances as $id => $instance) {
      $result->addCacheableDependency($instance);
      if (!$instance->status()) {
        continue;
      }
      $plugin_id = $instance->get('plugin');
      $plugin = $this->pluginManager->createWithInstance($plugin_id, $instance);
      $value = $plugin->value();
      $attrs = method_exists($plugin, 'spanExtraAttributes') ? $plugin->spanExtraAttributes() : [];

      $span = DynamicTokenSpanRenderer::render($id, $plugin_id, (int) $instance->get('speed'), $value, $attrs);
      $replacements[$id] = $span;

      $speed = max(1, (int) $instance->get('speed'));
      $min_speed = Cache::mergeMaxAges($min_speed, $speed);

      $attachments = array_merge_recursive($attachments, $plugin->attachments());
    }

    if ($replacements) {
      // Only replace text nodes. Inserting markup into an attribute or a raw
      // text element can change the HTML structure after security filtering.
      $document = Html::load($text);
      $xpath = new \DOMXPath($document);
      $nodes = $xpath->query('//body//text()[not(ancestor::script or ancestor::style or ancestor::textarea or ancestor::title or ancestor::code or ancestor::pre)]');
      foreach (iterator_to_array($nodes) as $node) {
        $parts = preg_split('/(\[dynamic:[a-z0-9_]+\])/', $node->nodeValue, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $part) {
          if (preg_match('/^\[dynamic:([a-z0-9_]+)\]$/', $part, $match) && isset($replacements[$match[1]])) {
            $span_document = Html::load($replacements[$match[1]]);
            $replacement = $document->importNode($span_document->getElementsByTagName('span')->item(0), TRUE);
          }
          else {
            $replacement = $document->createTextNode($part);
          }
          $node->parentNode->insertBefore($replacement, $node);
        }
        $node->parentNode->removeChild($node);
      }
      $result->setProcessedText(Html::serialize($document));
    }

    // Set cacheability directly on the FilterProcessResult.
    if (is_int($min_speed)) {
      $result->setCacheMaxAge($min_speed);
    }

    $result->setAttachments($attachments);
    return $result;
  }

}
