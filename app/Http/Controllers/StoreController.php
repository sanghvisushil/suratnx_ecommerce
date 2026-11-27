<?php

namespace App\Http\Controllers;

use App\Models\{Banner, Category, Product, Setting, Order};
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class StoreController extends Controller
{
  public function home()
  {
    $categories = Category::active()
      ->withCount(['products' => fn($query) => $query->where('status', 'active')])
      ->orderBy('sort_order')
      ->get();
    $featuredTabs = collect(['new' => 'New Arrivals', 'best' => 'Best Sellers', 'trending' => 'Trending'])
      ->mapWithKeys(fn($label, $tag) => [$tag => [
        'label' => $label,
        'products' => Product::active()->with(['category', 'images', 'coupon'])->whereJsonContains('tags', $tag)->latest()->take(8)->get(),
      ]]);
    $testimonials = \App\Models\ProductReview::query()
      ->approved()
      ->whereNotNull('comment')
      ->where('comment', '<>', '')
      ->with(['user', 'product'])
      ->latest()
      ->take(3)
      ->get();
    $productImages = $featuredTabs->flatMap(fn($tab) => $tab['products'])->unique('id')->flatMap->images;
    $heroImage = $productImages->first();
    $promoImage = $productImages->skip(1)->first() ?? $heroImage;
    $banners = Banner::active()->orderBy('sort_order')->orderBy('id')->get();
    $settings = Setting::all_();

    // Log::info('Home page accessed', [
    //  'testimonials_count' => $testimonials
    // ]);

    return view('store.home-dynamic', compact('categories', 'featuredTabs', 'testimonials', 'heroImage', 'promoImage', 'banners', 'settings'));
  }
  public function shop(Request $request)
  {
    $query = Product::active()->with(['category', 'images', 'coupon']);
    $searchInput = $request->input('q');
    $search = is_string($searchInput) ? mb_substr(trim($searchInput), 0, 100) : '';
    $categoryInput = $request->input('cat');
    $categorySlug = is_string($categoryInput) ? mb_substr($categoryInput, 0, 100) : '';
    $tagInput = $request->input('tag');
    $tag = is_string($tagInput) && in_array($tagInput, ['new', 'best', 'trending', 'sale'], true) ? $tagInput : '';
    $sortInput = $request->input('sort', 'featured');
    $sort = is_string($sortInput) && in_array($sortInput, ['featured', 'newest', 'price-asc', 'price-desc', 'rating', 'name'], true)
      ? $sortInput
      : 'featured';
    $stockInput = $request->input('stock');
    $inStock = in_array($stockInput, ['1', 1, true, 'true', 'on', 'yes'], true);
    $minInput = $request->input('min');
    $maxInput = $request->input('max');
    $minimumPrice = is_numeric($minInput) && is_finite((float) $minInput) && (float) $minInput >= 0 ? (string) $minInput : null;
    $maximumPrice = is_numeric($maxInput) && is_finite((float) $maxInput) && (float) $maxInput >= 0 ? (string) $maxInput : null;
    $fabricOptions = Product::active()->whereNotNull('fabric')->where('fabric', '<>', '')->distinct()->orderBy('fabric')->pluck('fabric');
    $widthOptions = Product::active()->whereNotNull('width')->where('width', '<>', '')->distinct()->orderBy('width')->pluck('width');
    $colorOptions = Product::active()
      ->whereNotNull('colors')
      ->where('colors', '<>', '')
      ->distinct()
      ->pluck('colors')
      ->flatMap(fn ($colors) => preg_split('/[,;|]/', $colors) ?: [])
      ->map(fn ($color) => trim($color))
      ->filter()
      ->unique(fn ($color) => mb_strtolower($color))
      ->sort()
      ->values();
    $selectedFabrics = $this->selectedOptions($request->input('fabric'), $fabricOptions);
    $selectedColors = $this->selectedOptions($request->input('colors'), $colorOptions);
    $selectedWidths = $this->selectedOptions($request->input('width'), $widthOptions);
    $shopFilters = array_filter([
      'q' => $search !== '' ? $search : null,
      'cat' => $categorySlug !== '' ? $categorySlug : null,
      'tag' => $tag !== '' ? $tag : null,
      'min' => $minimumPrice,
      'max' => $maximumPrice,
      'stock' => $inStock ? '1' : null,
      'fabric' => $selectedFabrics ?: null,
      'colors' => $selectedColors ?: null,
      'width' => $selectedWidths ?: null,
      'sort' => $sort,
    ], fn($value) => $value !== null && $value !== '');

    if ($search !== '') {
      $query->where(fn($products) => $products
        ->where('name', 'like', '%' . $search . '%')
        ->orWhere('sku', 'like', '%' . $search . '%')
        ->orWhere('fabric', 'like', '%' . $search . '%')
        ->orWhere('description', 'like', '%' . $search . '%')
        ->orWhereHas('category', fn($categories) => $categories->where('name', 'like', '%' . $search . '%')));
    }
    if ($categorySlug !== '') {
      $query->whereHas('category', fn($categories) => $categories->where('slug', $categorySlug));
    }
    if (in_array($tag, ['new', 'best', 'trending'], true)) {
      $query->whereJsonContains('tags', $tag);
    } elseif ($tag === 'sale') {
      $query->whereNotNull('mrp')->whereColumn('mrp', '>', 'price');
    }
    if ($minimumPrice !== null) {
      $query->where('price', '>=', (float) $minimumPrice);
    }
    if ($maximumPrice !== null) {
      $query->where('price', '<=', (float) $maximumPrice);
    }
    if ($inStock) {
      $query->where('stock', '>', 0);
    }
    if ($selectedFabrics) {
      $query->whereIn('fabric', $selectedFabrics);
    }
    if ($selectedWidths) {
      $query->whereIn('width', $selectedWidths);
    }
    if ($selectedColors) {
      $query->where(function ($colorQuery) use ($selectedColors) {
        foreach ($selectedColors as $colorIndex => $color) {
          $color = mb_strtolower($color);
          $patterns = [$color];
          foreach ([',', ';', '|'] as $separator) {
            $patterns[] = $color . $separator . '%';
            $patterns[] = $color . $separator . ' %';
            $patterns[] = $color . ' ' . $separator . '%';
            $patterns[] = $color . ' ' . $separator . ' %';
            $patterns[] = '%' . $separator . $color . $separator . '%';
            $patterns[] = '%' . $separator . ' ' . $color . $separator . '%';
            $patterns[] = '%' . $separator . ' ' . $color . ' ' . $separator . '%';
            $patterns[] = '%' . $separator . $color;
            $patterns[] = '%' . $separator . ' ' . $color;
          }

          $colorQuery->where(function ($tokenQuery) use ($patterns) {
            foreach ($patterns as $patternIndex => $pattern) {
              $patternIndex === 0
                ? $tokenQuery->whereRaw('LOWER(colors) LIKE ?', [$pattern])
                : $tokenQuery->orWhereRaw('LOWER(colors) LIKE ?', [$pattern]);
            }
          }, null, null, $colorIndex === 0 ? 'and' : 'or');
        }
      });
    }

    switch ($sort) {
      case 'price-asc':
        $query->orderBy('price');
        break;
      case 'price-desc':
        $query->orderByDesc('price');
        break;
      case 'newest':
        $query->latest();
        break;
      case 'rating':
        $query->orderByDesc('rating')->orderByDesc('reviews_count');
        break;
      case 'name':
        $query->orderBy('name');
        break;
      default:
        $sort = 'featured';
        $query->orderByDesc('id');
    }

    $products = $query->paginate(12)->appends($shopFilters);
    $categories = Category::active()
      ->withCount(['products' => fn($products) => $products->where('status', 'active')])
      ->orderBy('sort_order')
      ->get();
    $activeCategory = $categories->firstWhere('slug', $categorySlug);
    $similarProducts = collect();
    if ($activeCategory) {
      $visibleProductIds = $products->getCollection()->modelKeys();
      $similarProducts = Product::active()
        ->with(['category', 'images', 'coupon'])
        ->where('category_id', $activeCategory->id)
        ->whereNotIn('id', $visibleProductIds)
        ->orderByDesc('rating')
        ->orderByDesc('reviews_count')
        ->take(4)
        ->get();

      if ($similarProducts->count() < 4) {
        $recommendationIds = array_merge($visibleProductIds, $similarProducts->modelKeys());
        $additionalProducts = Product::active()
          ->with(['category', 'images', 'coupon'])
          ->whereNotIn('id', $recommendationIds)
          ->orderByDesc('rating')
          ->orderByDesc('reviews_count')
          ->take(4 - $similarProducts->count())
          ->get();
        $similarProducts = $similarProducts->concat($additionalProducts);
      }
    }
    $categoryProductCount = Product::active()->count();
    $collections = [
      '' => 'All',
      'new' => 'New arrivals',
      'best' => 'Best sellers',
      'trending' => 'Trending',
      'sale' => 'On sale',
    ];
    $shopTitle = $search !== ''
      ? 'Results for "' . $search . '"'
      : ($activeCategory?->name
        ? $activeCategory->name . ' Fabrics'
        : ($tag && isset($collections[$tag]) ? $collections[$tag] : 'All Fabrics'));
    $shopDescription = $activeCategory?->description ?: 'Premium fabrics for designers, boutiques and homes.';

    return view('store.shop', compact(
      'products',
      'similarProducts',
      'categories',
      'activeCategory',
      'categoryProductCount',
      'collections',
      'fabricOptions',
      'colorOptions',
      'widthOptions',
      'shopTitle',
      'shopDescription',
      'sort',
      'shopFilters'
    ));
  }
  public function product(Product $product)
  {
    abort_unless($product->status === 'active' && $product->category()->where('is_active', true)->exists(), 404);
    $product->load(['category', 'images', 'coupon']);
    $product->rating = (float) ($product->reviews()->approved()->avg('rating') ?? 0);
    $product->reviews_count = (int) $product->reviews()->approved()->count();
    $related = Product::active()->with(['category', 'images', 'coupon'])->where('category_id', $product->category_id)->whereKeyNot($product->id)->take(4)->get();
    $reviews = $product->reviews()->approved()->with('user')->latest()->paginate(6);
    $customerReview = auth()->check()
      ? $product->reviews()->where('user_id', auth()->id())->first()
      : null;
    $alreadyReviewed = $customerReview && $customerReview->status !== 'Rejected';
    $canReview = auth()->check() && !$alreadyReviewed && \App\Models\Order::where('user_id', auth()->id())->where('status', 'Delivered')->whereHas('items', fn($q) => $q->where('product_id', $product->id))->exists();
    return view('store.product-detail', compact('product', 'related', 'reviews', 'canReview', 'alreadyReviewed'));
  }
  public function page(string $page)
  {
    abort_unless(in_array($page, ['about', 'policy']), 404);
    $settings = Setting::all_();
    return view('store.' . $page, compact('settings'));
  }
  public function track(Request $r)
  {
    $order = null;
    $contact = trim((string) $r->input('contact', $r->input('email', '')));
    if ($r->filled('order_no') && $contact !== '') {
      $order = Order::with(['items', 'timeline'])
        ->where('order_no', $r->input('order_no'))
        ->where(fn($query) => $query->where('email', $contact)->orWhere('phone', $contact))
        ->first();
    }
    $recentOrders = auth()->check()
      ? auth()->user()->orders()->with('items')->take(5)->get()
      : collect();
    return view('store.track', compact('order', 'recentOrders', 'contact'));
  }

  private function selectedOptions(mixed $input, Collection $options): array
  {
    if (!is_array($input)) {
      return [];
    }

    return collect(array_slice($input, 0, 20))
      ->filter(fn ($value) => is_string($value) && mb_strlen($value) <= 120 && $options->contains($value))
      ->unique()
      ->values()
      ->all();
  }
}
